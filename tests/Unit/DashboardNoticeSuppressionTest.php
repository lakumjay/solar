<?php

namespace Tests\Unit;

use App\Services\ISolarCloudService;
use PHPUnit\Framework\TestCase;

class DashboardNoticeSuppressionTest extends TestCase
{
    public function test_only_nilkanth_inverter_2_dashboard_notices_are_suppressed(): void
    {
        $notices = [
            ['type' => 'dust_soiling', 'company_name' => 'Nilkanth Green Energy', 'inverter_name' => 'Inverter 2', 'string_label' => 'PV 10'],
            ['type' => 'zero_current', 'company_name' => ' nilkanth   green energy ', 'inverter_name' => ' inverter  2 '],
            ['type' => 'dust_soiling', 'company_name' => 'Nilkanth Green Energy', 'inverter_name' => 'Inverter 1'],
            ['type' => 'dust_soiling', 'company_name' => 'Nilkanth Green Energy', 'inverter_name' => 'Inverter 3'],
            ['type' => 'dust_soiling', 'company_name' => 'Rajeshwari Solar', 'inverter_name' => 'Inverter 2'],
            ['type' => 'dust_soiling', 'company_name' => 'Sunrise Green Energy', 'inverter_name' => 'Inverter 2'],
            ['type' => 'dust_soiling', 'company_name' => 'Nilkanth Green Energy', 'inverter_name' => 'Inverter 20'],
        ];

        $kept = ISolarCloudService::withoutSuppressedDashboardNotices($notices);

        $this->assertCount(5, $kept);
        $this->assertSame(
            ['Inverter 1', 'Inverter 3', 'Inverter 2', 'Inverter 2', 'Inverter 20'],
            array_column($kept, 'inverter_name')
        );
        $this->assertSame('Rajeshwari Solar', $kept[2]['company_name']);
        $this->assertSame('Sunrise Green Energy', $kept[3]['company_name']);
    }
}
