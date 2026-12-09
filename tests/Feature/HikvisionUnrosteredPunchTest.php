<?php

namespace Tests\Feature;

use App\Http\Controllers\TimeCardController;
use App\Models\HikvisionDevice;
use App\Models\HikvisionEventLog;
use App\Services\Hikvision\HikvisionAttendanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class HikvisionUnrosteredPunchTest extends TestCase
{
    use RefreshDatabase;

    public function test_punch_without_a_roster_is_kept_and_can_be_imported_later(): void
    {
        $device = HikvisionDevice::create([
            'name' => 'Gate',
            'ip_address' => '192.0.2.10',
            'password_encrypted' => 'unused',
        ]);

        $this->app->instance(TimeCardController::class, new class extends TimeCardController {
            public int $calls = 0;

            public function __construct()
            {
            }

            public function attendance(Request $request)
            {
                $this->calls++;
                if ($this->calls === 1) {
                    return response()->json([
                        'message' => 'No roster assigned for this employee on this date',
                        'unrostered' => true,
                    ], 422);
                }

                return response()->json([
                    'message' => 'Attendance recorded',
                    'data' => ['id' => 9],
                ], 201);
            }
        });

        $service = app(HikvisionAttendanceService::class);
        $parsed = [
            'employee_no' => '1000',
            'date' => '2026-03-01',
            'time' => '08:00:00',
            'event_at' => Carbon::parse('2026-03-01 08:00:00'),
            'serial_no' => 55,
        ];

        $kept = $service->processPunch($device, $parsed, 'sync');
        $this->assertSame('unrostered', $kept['status']);
        $this->assertSame(1, HikvisionEventLog::where('status', 'unrostered')->count());

        $again = $service->reprocessUnrostered(['device_id' => $device->id]);
        $this->assertSame(1, $again['imported']);
        $this->assertSame(0, $again['still_unrostered']);
        $this->assertDatabaseHas('hikvision_event_logs', [
            'device_id' => $device->id,
            'serial_no' => 55,
            'status' => 'imported',
            'time_card_id' => 9,
        ]);
        $this->assertSame(1, HikvisionEventLog::count());
    }
}
