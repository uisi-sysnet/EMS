<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use Tests\TestCase;

class SystemHealthTest extends TestCase
{
    public function test_host_uptime_includes_reboot_date(): void
    {
        $method = new \ReflectionMethod(DashboardController::class, 'buildSystemHealth');
        $health = $method->invoke(new DashboardController);
        $this->assertNotEmpty($health['uptime']['since']);
        $this->assertGreaterThan(0, $health['uptime']['days'] * 1440 + $health['uptime']['hours'] * 60 + $health['uptime']['minutes']);
    }
}
