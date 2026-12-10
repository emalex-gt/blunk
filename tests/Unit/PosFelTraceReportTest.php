<?php

namespace Tests\Unit;

use App\Services\SuperAdmin\PosFelTraceReport;
use Tests\TestCase;

class PosFelTraceReportTest extends TestCase
{
    public function test_it_groups_complete_and_incomplete_traces_without_inventing_missing_durations(): void
    {
        $trace = '11111111-1111-4111-8111-111111111111';
        $events = collect([
            'submit_clicked', 'post_finished', 'destination_get_finished', 'inertia_on_success', 'destination_first_frame', 'print_open_started',
        ])->map(fn (string $phase, int $index) => [
            'trace_id' => $trace,
            'phase' => $phase,
            'duration_ms' => ($index + 1) * 100,
            'business_id' => 9,
            'environment' => 'production',
        ])->all();
        $events[] = [
            'trace_id' => '22222222-2222-4222-8222-222222222222',
            'phase' => 'submit_clicked',
            'duration_ms' => 25,
            'business_id' => 9,
            'environment' => 'test',
        ];

        $report = app(PosFelTraceReport::class)->summarize($events);

        $this->assertCount(2, $report['traces']);
        $this->assertEquals(600.0, $report['traces'][0]['click_to_print_ms']);
        $this->assertFalse($report['traces'][0]['incomplete']);
        $this->assertTrue($report['traces'][1]['incomplete']);
        $this->assertContains('post_finished', $report['traces'][1]['missing_phases']);
        $this->assertSame('production', $report['percentiles'][0]['environment']);
    }

    public function test_json_trace_is_complete_without_inertia_redirect_phases(): void
    {
        $events = array_map(fn (string $phase) => [
            'trace_id' => '11111111-1111-4111-8111-111111111111', 'phase' => $phase,
            'duration_ms' => 100, 'business_id' => 9, 'environment' => 'test',
        ], ['submit_clicked', 'post_finished', 'json_on_success', 'destination_first_frame', 'print_open_started']);

        $trace = app(PosFelTraceReport::class)->summarize($events)['traces'][0];

        $this->assertFalse($trace['incomplete']);
        $this->assertSame([], $trace['missing_phases']);
        $this->assertArrayNotHasKey('destination_get_finished', $trace['phases']);
    }

    public function test_perf_metrics_keep_checkout_modes_and_document_load_separate(): void
    {
        $event = ['trace_id' => '11111111-1111-4111-8111-111111111111', 'environment' => 'test'];
        $report = app(PosFelTraceReport::class)->summarize([
            $event + ['business_id' => 1, 'phase' => 'print_open_started', 'duration_ms' => 900],
            $event + ['business_id' => 2, 'phase' => 'json_on_success', 'duration_ms' => 600],
            $event + ['business_id' => 2, 'phase' => 'print_open_started', 'duration_ms' => 630],
            $event + ['business_id' => 2, 'phase' => 'print_document_loaded', 'duration_ms' => 850],
        ]);
        [$inertia, $json] = $report['traces'];
        $this->assertSame('inertia', $inertia['checkout_mode']);
        $this->assertNull($inertia['click_to_document_loaded_ms']);
        $this->assertSame('json', $json['checkout_mode']);
        $this->assertSame(630, $json['click_to_print_ms']);
        $this->assertSame(850, $json['click_to_document_loaded_ms']);
        $samples = collect($report['percentiles'])->where('phase', 'print_open_started')->keyBy('checkout_mode');
        $this->assertCount(2, $samples);
        $this->assertSame(900.0, $samples['inertia']['median_ms']);
        $this->assertSame(630.0, $samples['json']['median_ms']);
    }
}
