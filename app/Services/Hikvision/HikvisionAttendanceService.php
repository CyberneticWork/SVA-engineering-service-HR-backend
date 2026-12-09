<?php

namespace App\Services\Hikvision;

use App\Http\Controllers\TimeCardController;
use App\Models\employee;
use App\Models\HikvisionDevice;
use App\Models\HikvisionEventLog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class HikvisionAttendanceService
{
    public function __construct(
        private HikvisionIsapiClient $client,
        private HikvisionEventParser $parser,
    ) {
    }

    public function syncDevice(HikvisionDevice $device, ?Carbon $from = null, ?Carbon $to = null): array
    {
        if (!$device->is_active) {
            return ['ok' => false, 'imported' => 0, 'skipped' => 0, 'errors' => ['Device is inactive']];
        }

        if (!$device->polling_enabled && !$this->client->shouldUseCloudBridge($device)) {
            return ['ok' => false, 'imported' => 0, 'skipped' => 0, 'errors' => ['Polling disabled']];
        }

        $from = $from ?? ($device->last_sync_at
            ? $device->last_sync_at->copy()->subMinutes(2)
            : now()->subDays(7));
        $to = $to ?? now();

        $pull = $this->client->fetchAllAccessEvents($device, $from, $to);

        // Cloud bridge mode: no LAN pull — return notice (bridge posts punches separately)
        if (($pull['mode'] ?? null) === 'cloud-bridge') {
            $device->update(['last_sync_at' => now(), 'last_error' => null]);
            return $pull;
        }

        if (!$pull['ok']) {
            $device->update(['last_error' => $pull['message'] ?? 'Sync failed']);
            return [
                'ok' => false,
                'imported' => 0,
                'skipped' => 0,
                'errors' => [$pull['message'] ?? 'Sync failed'],
                'raw_events' => 0,
            ];
        }

        $imported = 0;
        $skipped = 0;
        $unrostered = 0;
        $errors = [];
        $maxSerial = (int) ($device->last_serial_no ?? 0);

        foreach ($pull['events'] as $rawEvent) {
            $parsed = $this->parser->parseAccessEvent($rawEvent);
            if (!$parsed) {
                $skipped++;
                continue;
            }

            $outcome = $this->processPunch($device, $parsed, 'sync');

            if ($outcome['status'] === 'imported') {
                $imported++;
            } elseif ($outcome['status'] === 'duplicate') {
                $skipped++;
            } elseif ($outcome['status'] === 'unrostered') {
                $unrostered++;
            } else {
                $errors[] = $outcome['message'] ?? 'Unknown error';
                $skipped++;
            }

            if (!empty($parsed['serial_no']) && $parsed['serial_no'] > $maxSerial) {
                $maxSerial = $parsed['serial_no'];
            }
        }

        $rawCount = (int) ($pull['raw_events'] ?? count($pull['events']));
        if ($rawCount === 0) {
            $msg = 'Device connected, but no events in range. Put thumb again, wait 2–3 seconds, then Sync now.';
        } elseif ($imported > 0) {
            $msg = "Synced {$imported} new punch(es) ({$skipped} already imported).";
            if ($unrostered > 0) {
                $msg .= " {$unrostered} punch(es) kept for HR review (no roster on that date).";
            }
        } elseif ($unrostered > 0) {
            $msg = "Found {$rawCount} event(s). {$unrostered} punch(es) kept for HR review (no roster on that date).";
        } else {
            $msg = "Found {$rawCount} event(s) on device — all already in Time Card. Put a new thumb, then Sync again.";
        }

        $device->update([
            'last_sync_at' => now(),
            'last_serial_no' => $maxSerial,
            'last_event_at' => ($imported > 0 || $unrostered > 0) ? now() : $device->last_event_at,
            'last_error' => ($imported === 0 && $rawCount === 0 && $unrostered === 0)
                ? $msg
                : (empty($errors) ? null : implode('; ', array_slice($errors, 0, 3))),
        ]);

        return [
            'ok' => true,
            'mode' => 'lan',
            'lan_mode' => true,
            'imported' => $imported,
            'skipped' => $skipped,
            'unrostered' => $unrostered,
            'raw_events' => $rawCount,
            'errors' => array_slice($errors, 0, 10),
            'message' => $msg,
        ];
    }

    public function handleWebhook(HikvisionDevice $device, Request $request): array
    {
        if (!$device->is_active || !$device->webhook_enabled) {
            return ['imported' => 0, 'skipped' => 0, 'message' => 'Webhook disabled'];
        }

        $events = $this->parser->parseWebhookPayload($request);

        return $this->importParsedEvents($device, $events, 'webhook');
    }

    /** Office bridge agent: { punches: [ { empNo, date, time, serialNo? } ] } */
    public function handleAgentPunches(HikvisionDevice $device, Request $request): array
    {
        if (!$device->is_active) {
            return ['imported' => 0, 'skipped' => 0, 'message' => 'Device inactive'];
        }

        $events = $this->parser->parseWebhookPayload($request);

        return $this->importParsedEvents($device, $events, 'bridge');
    }

    private function importParsedEvents(HikvisionDevice $device, array $events, string $source): array
    {
        $imported = 0;
        $skipped = 0;
        $unrostered = 0;
        $errors = [];

        foreach ($events as $parsed) {
            if (!$parsed) {
                $skipped++;
                continue;
            }

            $outcome = $this->processPunch($device, $parsed, $source);

            if ($outcome['status'] === 'imported') {
                $imported++;
            } elseif ($outcome['status'] === 'unrostered') {
                $unrostered++;
            } else {
                $skipped++;
                if ($outcome['status'] === 'error' && !empty($outcome['message'])) {
                    $errors[] = $outcome['message'].' (device ID '.($parsed['employee_no'] ?? '?').')';
                }
            }
        }

        $errors = array_values(array_unique($errors));
        $device->update([
            'last_event_at' => ($imported > 0 || $unrostered > 0) ? now() : $device->last_event_at,
            'last_error' => empty($errors) ? null : implode('; ', array_slice($errors, 0, 3)),
        ]);

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'unrostered' => $unrostered,
            'errors' => array_slice($errors, 0, 50),
        ];
    }

    public function processPunch(HikvisionDevice $device, array $parsed, string $source): array
    {
        $eventAt = $parsed['event_at'] instanceof Carbon
            ? $parsed['event_at']
            : Carbon::parse($parsed['event_at']);

        // Serial numbers recycle — unique by device + serial + event time.
        // Rejected punches (e.g. employee not in HR yet) are retried when the bridge sends them again.
        if (!empty($parsed['serial_no'])) {
            $dup = HikvisionEventLog::where('device_id', $device->id)
                ->where('serial_no', $parsed['serial_no'])
                ->where('event_time', $eventAt)
                ->whereNotIn('status', ['error', HikvisionEventLog::STATUS_UNROSTERED])
                ->exists();

            if ($dup) {
                return ['status' => 'duplicate', 'message' => 'Event already processed'];
            }
        }

        // Soft duplicate within 5 seconds for same employee on device
        $recent = HikvisionEventLog::where('device_id', $device->id)
            ->where('employee_no', $parsed['employee_no'])
            ->where('status', 'imported')
            ->whereBetween('event_time', [
                $eventAt->copy()->subSeconds(5),
                $eventAt->copy()->addSeconds(5),
            ])
            ->exists();

        if ($recent) {
            $this->closeUnrosteredAsSkipped($device, $parsed, $eventAt, 'Duplicate within 5 seconds');

            return ['status' => 'duplicate', 'message' => 'Duplicate within 5 seconds'];
        }

        $request = Request::create('/api/attendance', 'POST', [
            'empno' => $parsed['employee_no'],
            'date' => $parsed['date'],
            'time' => $parsed['time'],
        ]);

        try {
            $response = app(TimeCardController::class)->attendance($request);
            $statusCode = $response->getStatusCode();
            $payload = json_decode($response->getContent(), true);

            if ($statusCode === 201) {
                $timeCardId = $payload['data']['id'] ?? null;

                $this->saveEventLog($device, $parsed, $eventAt, $source, [
                    'time_card_id' => $timeCardId,
                    'status' => 'imported',
                    'message' => $payload['message'] ?? null,
                ]);

                if (!empty($parsed['serial_no']) && $parsed['serial_no'] > (int) $device->last_serial_no) {
                    $device->update([
                        'last_serial_no' => $parsed['serial_no'],
                        'last_event_at' => now(),
                    ]);
                } else {
                    $device->update(['last_event_at' => now()]);
                }

                return ['status' => 'imported', 'time_card_id' => $timeCardId];
            }

            if ($statusCode === 409) {
                $this->saveEventLog($device, $parsed, $eventAt, $source, [
                    'status' => 'skipped',
                    'message' => $payload['message'] ?? 'Duplicate within 5 minutes',
                ]);

                return ['status' => 'duplicate', 'message' => $payload['message'] ?? null];
            }

            if ($this->isUnrosteredRejection($statusCode, is_array($payload) ? $payload : [])) {
                $messageText = (string) ($payload['message'] ?? 'No roster assigned for this employee on this date');
                $this->saveEventLog($device, $parsed, $eventAt, $source, [
                    'status' => HikvisionEventLog::STATUS_UNROSTERED,
                    'message' => $messageText,
                ]);

                Log::info('Hikvision punch kept for review (no roster)', [
                    'device_id' => $device->id,
                    'employee_no' => $parsed['employee_no'],
                    'date' => $parsed['date'] ?? null,
                    'message' => $messageText,
                ]);

                return ['status' => 'unrostered', 'message' => $messageText];
            }

            $message = $payload['message'] ?? ($payload['errors'] ?? 'Attendance rejected');

            $this->saveEventLog($device, $parsed, $eventAt, $source, [
                'status' => 'error',
                'message' => is_array($message) ? json_encode($message) : $message,
            ]);

            Log::info('Hikvision punch rejected', [
                'device_id' => $device->id,
                'employee_no' => $parsed['employee_no'],
                'message' => $message,
            ]);

            return ['status' => 'error', 'message' => is_array($message) ? json_encode($message) : $message];
        } catch (\Throwable $e) {
            Log::error('Hikvision punch failed', [
                'device_id' => $device->id,
                'employee_no' => $parsed['employee_no'],
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    private function saveEventLog(HikvisionDevice $device, array $parsed, Carbon $eventAt, string $source, array $fields): void
    {
        $attrs = array_merge([
            'employee_no' => $parsed['employee_no'],
            'event_time' => $eventAt,
            'source' => $source,
        ], $fields);

        if (!empty($parsed['serial_no'])) {
            $existing = HikvisionEventLog::where('device_id', $device->id)
                ->where('serial_no', $parsed['serial_no'])
                ->first();
            if ($existing) {
                $sameTime = $existing->event_time && $existing->event_time->equalTo($eventAt);
                $retryable = in_array($existing->status, ['error', HikvisionEventLog::STATUS_UNROSTERED], true);
                // Serial numbers recycle. Do not replace an already kept punch for a different time.
                if (!$sameTime && !$retryable) {
                    return;
                }
                if (($fields['status'] ?? '') !== 'imported') {
                    $attrs['time_card_id'] = null;
                }
                $existing->fill($attrs)->save();

                return;
            }

            HikvisionEventLog::create(array_merge($attrs, [
                'device_id' => $device->id,
                'serial_no' => $parsed['serial_no'],
            ]));

            return;
        }

        HikvisionEventLog::create(array_merge($attrs, [
            'device_id' => $device->id,
            'serial_no' => null,
        ]));
    }

    private function closeUnrosteredAsSkipped(HikvisionDevice $device, array $parsed, Carbon $eventAt, string $message): void
    {
        $query = HikvisionEventLog::query()
            ->where('device_id', $device->id)
            ->where('status', HikvisionEventLog::STATUS_UNROSTERED);
        if (!empty($parsed['serial_no'])) {
            $query->where('serial_no', $parsed['serial_no']);
        } else {
            $query->where('employee_no', $parsed['employee_no'])
                ->whereBetween('event_time', [
                    $eventAt->copy()->subSeconds(5),
                    $eventAt->copy()->addSeconds(5),
                ]);
        }
        $query->update([
            'status' => 'skipped',
            'message' => $message,
            'time_card_id' => null,
        ]);
    }

    private function isUnrosteredRejection(int $statusCode, array $payload): bool
    {
        if ($statusCode !== 422) {
            return false;
        }
        if (!empty($payload['unrostered'])) {
            return true;
        }
        $message = $payload['message'] ?? '';

        return is_string($message) && str_contains($message, 'No roster assigned');
    }

    /**
     * Punches the device recorded on a day with no roster, grouped by employee and date.
     *
     * @param  array{device_id?:int,employee_no?:string,employee_id?:int,from_date?:string,to_date?:string,ids?:array}  $filters
     */
    public function listUnrostered(array $filters = []): array
    {
        $logs = $this->unrosteredQuery($filters)
            ->with('device:id,name')
            ->orderBy('event_time')
            ->orderBy('id')
            ->get();

        $numbers = $logs->pluck('employee_no')->filter()->unique()->values();
        $employees = $numbers->isEmpty()
            ? collect()
            : employee::query()->whereIn('attendance_employee_no', $numbers->all())->get()->keyBy('attendance_employee_no');

        $groups = [];
        foreach ($logs as $log) {
            $when = $log->event_time instanceof Carbon
                ? $log->event_time->copy()->timezone(config('app.timezone'))
                : Carbon::parse($log->event_time)->timezone(config('app.timezone'));
            $date = $when->toDateString();
            $empNo = (string) $log->employee_no;
            $key = $empNo.'|'.$date;
            if (!isset($groups[$key])) {
                $employeeRow = $employees->get($empNo);
                $groups[$key] = [
                    'employee_no' => $empNo,
                    'employee_id' => $employeeRow?->id,
                    'employee_name' => $employeeRow?->full_name,
                    'date' => $date,
                    'punch_count' => 0,
                    'punches' => [],
                ];
            }
            $groups[$key]['punch_count']++;
            $groups[$key]['punches'][] = [
                'id' => $log->id,
                'device_id' => $log->device_id,
                'device_name' => $log->device->name ?? null,
                'serial_no' => $log->serial_no,
                'time' => $when->format('H:i:s'),
                'event_time' => $when->toIso8601String(),
                'status' => $log->status,
                'message' => $log->message,
                'source' => $log->source,
            ];
        }

        return [
            'data' => array_values($groups),
            'total_punches' => $logs->count(),
            'total_days' => count($groups),
        ];
    }

    /**
     * Try unrostered punches again. A day that now has a roster becomes a time card.
     *
     * @param  array{device_id?:int,employee_no?:string,employee_id?:int,from_date?:string,to_date?:string,ids?:array}  $filters
     */
    public function reprocessUnrostered(array $filters = []): array
    {
        $logs = $this->unrosteredQuery($filters)
            ->with('device')
            ->orderBy('event_time')
            ->orderBy('serial_no')
            ->orderBy('id')
            ->get();

        $imported = 0;
        $still = 0;
        $skipped = 0;
        $errors = [];

        foreach ($logs as $log) {
            $device = $log->device;
            if (!$device) {
                $still++;
                continue;
            }
            $eventAt = $log->event_time instanceof Carbon
                ? $log->event_time->copy()->timezone(config('app.timezone'))
                : Carbon::parse($log->event_time)->timezone(config('app.timezone'));
            $outcome = $this->processPunch($device, [
                'employee_no' => (string) $log->employee_no,
                'date' => $eventAt->toDateString(),
                'time' => $eventAt->format('H:i:s'),
                'event_at' => $eventAt,
                'serial_no' => $log->serial_no,
            ], $log->source ?: 'reprocess');

            if ($outcome['status'] === 'imported') {
                $imported++;
            } elseif ($outcome['status'] === 'duplicate') {
                $skipped++;
            } elseif ($outcome['status'] === 'unrostered') {
                $still++;
            } else {
                $still++;
                if (!empty($outcome['message'])) {
                    $errors[] = (string) $outcome['message'];
                }
            }
        }

        return [
            'matched' => $logs->count(),
            'imported' => $imported,
            'still_unrostered' => $still,
            'skipped' => $skipped,
            'errors' => array_slice(array_values(array_unique($errors)), 0, 20),
        ];
    }

    private function unrosteredQuery(array $filters)
    {
        $query = HikvisionEventLog::query()->where('status', HikvisionEventLog::STATUS_UNROSTERED);

        if (!empty($filters['device_id'])) {
            $query->where('device_id', (int) $filters['device_id']);
        }
        if (!empty($filters['ids']) && is_array($filters['ids'])) {
            $query->whereIn('id', array_map('intval', $filters['ids']));
        }
        if (!empty($filters['employee_no'])) {
            $query->where('employee_no', trim((string) $filters['employee_no']));
        }
        if (!empty($filters['employee_id'])) {
            $employeeRow = employee::find((int) $filters['employee_id']);
            if (!$employeeRow) {
                $query->whereRaw('1 = 0');
            } else {
                $raw = trim((string) $employeeRow->attendance_employee_no);
                $alts = array_values(array_unique(array_filter([
                    $raw,
                    ctype_digit($raw) ? ltrim($raw, '0') : null,
                ])));
                $query->whereIn('employee_no', $alts !== [] ? $alts : ['']);
            }
        }
        if (!empty($filters['from_date'])) {
            $query->where('event_time', '>=', Carbon::parse($filters['from_date'])->startOfDay());
        }
        if (!empty($filters['to_date'])) {
            $query->where('event_time', '<=', Carbon::parse($filters['to_date'])->endOfDay());
        }

        return $query;
    }
}
