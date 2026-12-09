<?php

namespace Tests\Unit;

use App\Models\HikvisionDevice;
use App\Services\Hikvision\HikvisionIsapiClient;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HikvisionAcsEventPagingTest extends TestCase
{
    /** @var array<int, string> */
    private array $searchIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['hikvision.force_lan_mode' => '1']);
    }

    public function test_full_month_is_fetched_when_total_matches_is_zero_and_status_is_more(): void
    {
        $positions = [];
        $startTimes = [];
        $this->fakeAcsEvent($positions, $startTimes, 'more');

        $result = $this->client()->fetchAllAccessEvents(
            $this->device(),
            Carbon::parse('2026-03-01')->startOfDay(),
            Carbon::parse('2026-03-30')->endOfDay(),
        );

        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['errors']);
        $this->assertSame(900, count($result['events']));
        $this->assertMonthDaysPresent($result['events']);
        $this->assertContains(0, $positions);
        $this->assertContains(870, $positions);
        $this->assertCount(30, $positions);
        $this->assertCount(1, array_unique($this->searchIds), 'searchID must stay stable across pages');
        $this->assertNotEmpty($startTimes);
        $this->assertStringStartsWith('2026-03-01', $startTimes[0]);
    }

    public function test_full_month_is_fetched_when_total_matches_counts_every_page(): void
    {
        $positions = [];
        $startTimes = [];
        $this->fakeAcsEvent($positions, $startTimes, 'total');

        $result = $this->client()->fetchAllAccessEvents(
            $this->device(),
            Carbon::parse('2026-03-01')->startOfDay(),
            Carbon::parse('2026-03-30')->endOfDay(),
        );

        $this->assertTrue($result['ok']);
        $this->assertSame(900, count($result['events']));
        $this->assertMonthDaysPresent($result['events']);
        $this->assertContains(870, $positions);
        $this->assertCount(30, $positions);
    }

    public function test_non_2xx_later_page_fails_instead_of_returning_a_partial_month(): void
    {
        $positions = [];
        $startTimes = [];
        $this->fakeAcsEvent($positions, $startTimes, 'http-error');

        $result = $this->client()->fetchAllAccessEvents(
            $this->device(),
            Carbon::parse('2026-03-01')->startOfDay(),
            Carbon::parse('2026-03-30')->endOfDay(),
        );

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['errors']);
        $this->assertStringContainsString('500', implode(' ', $result['errors']));
        $this->assertStringContainsString('500', (string) $result['message']);
        $days = $this->eventDays($result['events']);
        $this->assertArrayNotHasKey('2026-03-30', $days);
        $this->assertNotContains(870, $positions);
    }

    public function test_zero_num_of_matches_advances_by_the_rows_returned(): void
    {
        $positions = [];
        $startTimes = [];
        $this->fakeAcsEvent($positions, $startTimes, 'zero-count');

        $result = $this->client()->fetchAllAccessEvents(
            $this->device(),
            Carbon::parse('2026-03-01')->startOfDay(),
            Carbon::parse('2026-03-30')->endOfDay(),
        );

        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['errors']);
        $this->assertMonthDaysPresent($result['events']);
        $this->assertSame(range(0, 870, 30), $positions);
    }

    public function test_page_limit_fails_when_the_device_still_has_more(): void
    {
        $positions = [];
        $startTimes = [];
        $this->fakeAcsEvent($positions, $startTimes, 'capped');

        $result = $this->client()->fetchAllAccessEvents(
            $this->device(),
            Carbon::parse('2026-03-01')->startOfDay(),
            Carbon::parse('2026-03-30')->endOfDay(),
        );

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('page limit', strtolower(implode(' ', $result['errors'])));
        $this->assertStringContainsString('page limit', strtolower((string) $result['message']));
        $this->assertCount(300, $positions);
        $this->assertSame(299, max($positions));
        $this->assertNotContains(300, $positions);
    }

    private function client(): HikvisionIsapiClient
    {
        return new HikvisionIsapiClient();
    }

    private function device(): HikvisionDevice
    {
        $device = new class extends HikvisionDevice {
            public function getPasswordAttribute(): ?string
            {
                return 'test-password';
            }
        };
        $device->id = 1;
        $device->ip_address = '192.0.2.10';
        $device->port = 443;
        $device->username = 'admin';

        return $device;
    }

    /**
     * @param  array<int, int>  $positions
     * @param  array<int, string>  $startTimes
     */
    private function fakeAcsEvent(array &$positions, array &$startTimes, string $mode): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$positions, &$startTimes, $mode) {
            $payload = $request->data();
            if (!is_array($payload) || !isset($payload['AcsEventCond'])) {
                $decoded = json_decode($request->body(), true);
                $payload = is_array($decoded) ? $decoded : [];
            }
            $cond = $payload['AcsEventCond'] ?? [];
            $major = (int) ($cond['major'] ?? -1);
            $minor = (int) ($cond['minor'] ?? -1);
            $position = (int) ($cond['searchResultPosition'] ?? 0);

            if ($major !== 5 || $minor !== 38) {
                return Http::response([
                    'AcsEvent' => [
                        'numOfMatches' => 0,
                        'totalMatches' => 0,
                        'responseStatusStrg' => 'NO MATCH',
                    ],
                ]);
            }

            $positions[] = $position;
            $startTimes[] = (string) ($cond['startTime'] ?? '');
            $this->searchIds[] = (string) ($cond['searchID'] ?? '');

            if ($mode === 'http-error' && $position > 0) {
                return Http::response('page failed', 500);
            }

            if ($mode === 'capped') {
                return Http::response([
                    'AcsEvent' => [
                        'numOfMatches' => 1,
                        'totalMatches' => 0,
                        'responseStatusStrg' => 'MORE',
                        'InfoList' => [[
                            'serialNo' => 100000 + $position,
                            'time' => '2026-03-01T08:00:00+05:30',
                            'employeeNoString' => '1000',
                            'major' => 5,
                            'minor' => 38,
                        ]],
                    ],
                ]);
            }

            $day = intdiv($position, 30) + 1;
            if ($day > 30) {
                return Http::response([
                    'AcsEvent' => [
                        'numOfMatches' => 0,
                        'totalMatches' => $mode === 'total' ? 900 : 0,
                        'responseStatusStrg' => 'OK',
                        'InfoList' => [],
                    ],
                ]);
            }

            $date = sprintf('2026-03-%02d', $day);
            $rows = [];
            for ($i = 0; $i < 30; $i++) {
                $rows[] = [
                    'serialNo' => $day * 1000 + $i,
                    'time' => sprintf('%sT08:%02d:00+05:30', $date, $i),
                    'employeeNoString' => (string) (1000 + ($i % 10)),
                    'major' => 5,
                    'minor' => 38,
                ];
            }

            $status = 'OK';
            if (in_array($mode, ['more', 'http-error', 'zero-count'], true) && $day < 30) {
                $status = 'MORE';
            }

            return Http::response([
                'AcsEvent' => [
                    'numOfMatches' => $mode === 'zero-count' ? 0 : 30,
                    'totalMatches' => $mode === 'total' ? 900 : 0,
                    'responseStatusStrg' => $status,
                    'InfoList' => $rows,
                ],
            ]);
        });
    }

    private function assertMonthDaysPresent(array $events): void
    {
        $days = $this->eventDays($events);
        for ($day = 1; $day <= 30; $day++) {
            $key = sprintf('2026-03-%02d', $day);
            $this->assertArrayHasKey($key, $days, 'missing '.$key);
        }
    }

    /**
     * @return array<string, true>
     */
    private function eventDays(array $events): array
    {
        $days = [];
        foreach ($events as $event) {
            $time = (string) ($event['time'] ?? $event['dateTime'] ?? '');
            if ($time !== '') {
                $days[substr($time, 0, 10)] = true;
            }
        }

        return $days;
    }
}
