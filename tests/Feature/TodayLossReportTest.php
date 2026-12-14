<?php

namespace Tests\Feature;

use App\Models\DailyInverterOutput;
use App\Models\DailyReading;
use App\Models\Inverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesSolarData;
use Tests\TestCase;

class TodayLossReportTest extends TestCase
{
    use CreatesSolarData, RefreshDatabase;

    private function reading($company, string $date, float $generation, $plantUnits): void
    {
        $inverter = Inverter::create(['company_id' => $company->id, 'name' => 'Inverter 1']);
        $reading = DailyReading::create([
            'company_id' => $company->id,
            'reading_date' => $date,
            'plant_export_unit' => $plantUnits,
        ]);
        DailyInverterOutput::create([
            'daily_reading_id' => $reading->id,
            'inverter_id' => $inverter->id,
            'generation' => $generation,
        ]);
    }

    public function test_missing_day_is_no_data_with_latest_date_not_a_zero_bill(): void
    {
        $company = $this->solarCompany(['name' => 'Sunrise Green Energy']);
        $this->reading($company, '2026-12-13', 1000, 980);

        $this->actingAs($this->superAdmin())
            ->getJson('/api/billing/today-loss-report?date=2026-12-14&month=2026-12')
            ->assertOk()
            ->assertJsonPath('latest_available_date', '2026-12-13')
            ->assertJsonPath('day_summary.has_data', false)
            ->assertJsonPath('day_summary.estimated_amount', null)
            ->assertJsonPath('companies_day.0.warnings.0', 'no_reading');
    }

    public function test_unconfirmed_rate_hides_amount_and_meter_excess_is_warned(): void
    {
        $first = $this->solarCompany(['name' => 'Sunrise Green Energy']);
        $second = $this->solarCompany(['name' => 'Rajeshwari Solar']);
        // Combined inverter is above combined meter, but the second plant
        // alone has meter export above generation. That must stay visible.
        $this->reading($first, '2026-12-13', 1000, 900);
        $this->reading($second, '2026-12-13', 500, 560);

        $this->actingAs($this->superAdmin())
            ->getJson('/api/billing/today-loss-report?date=2026-12-13&month=2026-12')
            ->assertOk()
            ->assertJsonPath('day_summary.has_data', true)
            ->assertJsonPath('day_summary.is_partial', true)
            ->assertJsonPath('day_summary.internal_loss', 100)
            ->assertJsonPath('day_summary.meter_excess', 60)
            ->assertJsonPath('day_summary.rate_confirmed', false)
            ->assertJsonPath('day_summary.estimated_amount', null)
            ->assertJsonPath('day_summary.effective_rate_credited', null)
            ->assertJsonPath('month_summary.warning_days', 1)
            ->assertJsonPath('daily_history.0.meter_excess', 60);
    }

    public function test_meter_pending_is_partial_not_zero_loss(): void
    {
        $company = $this->solarCompany(['name' => 'Sunrise Green Energy']);
        $this->reading($company, '2026-12-13', 1000, null);

        $this->actingAs($this->superAdmin())
            ->getJson('/api/billing/today-loss-report?date=2026-12-13&month=2026-12')
            ->assertOk()
            ->assertJsonPath('companies_day.0.has_inverter_data', true)
            ->assertJsonPath('companies_day.0.has_meter_data', false)
            ->assertJsonPath('companies_day.0.warnings.0', 'meter_pending')
            ->assertJsonPath('day_summary.internal_loss', 0);
    }
}
