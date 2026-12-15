<?php
namespace Tests\Unit;
use App\Services\SolarDayState;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;
class SolarDayStateTest extends TestCase
{
    private function at(string $now, float $kw): array
    {
        return SolarDayState::classify(Carbon::parse($now), Carbon::parse('2026-12-15 07:12'), Carbon::parse('2026-12-15 18:02'), Carbon::parse('2026-12-16 07:13'), $kw);
    }
    public function test_before_sunrise_next_is_today(): void { $s=$this->at('2026-12-15 06:00',0); $this->assertSame('before_sunrise',$s['phase']); $this->assertSame('15 Dec 2026',$s['next_generation_date']); }
    public function test_daytime_zero_is_telemetry_not_night(): void { $s=$this->at('2026-12-15 12:00',0); $this->assertTrue($s['is_daytime']); $this->assertFalse($s['is_night']); $this->assertTrue($s['telemetry_unavailable']); }
    public function test_after_sunset_next_date_and_final(): void { $s=$this->at('2026-12-15 19:00',0); $this->assertSame('after_sunset',$s['phase']); $this->assertSame('16 Dec 2026',$s['next_generation_date']); $this->assertTrue($s['is_final']); $this->assertStringContainsString('Final Total',$s['eod_label']); }
    public function test_sunset_boundary_is_final(): void { $this->assertSame('after_sunset',$this->at('2026-12-15 18:02',10)['phase']); $this->assertSame('daytime',$this->at('2026-12-15 18:01',10)['phase']); }
    public function test_heat_zero_not_minus_zero(): void { $this->assertSame('0%',SolarDayState::heatLossLabel(0)); $this->assertSame('-4.5%',SolarDayState::heatLossLabel(4.5)); }
}
