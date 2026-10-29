<?php

namespace Tests\Database;

use App\Application\Printing;
use App\Infrastructure\Printing\PrinterBackend;
use App\Jobs\CheckPrint;
use App\Livewire\Printers;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\ReusesDatabaseSchema;
use Tests\Support\WorkflowFixtures;
use Tests\TestCase;

class PrintRecoveryTest extends TestCase
{
    use ReusesDatabaseSchema;
    use WorkflowFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function accepted(string $scenario = 'ready'): array
    {
        $actor = $this->operator(true);
        $printing = app(Printing::class);
        $printer = $printing->configure($actor, ['name' => 'Synthetic', 'backend' => 'replay', 'uri' => 'ipp://192.0.2.10:631/ipp/print', 'credential_ref' => null, 'replay_scenario' => $scenario]);
        $id = $printing->request($actor, $printer, null);
        $printing->submit($id);

        return [$actor, $printer, $id];
    }

    public function test_fresh_exact_job_evidence_is_required_for_completion_and_scheduler_reconciles(): void
    {
        [$actor, $printer, $id] = $this->accepted();
        app(Printing::class)->enqueue();
        Queue::assertPushed(CheckPrint::class, fn ($job) => $job->jobId === $id);
        app(Printing::class)->poll($id);
        $this->assertSame('completed', DB::table('print_jobs')->where('id', $id)->value('state'));
        $observation = DB::table('print_observations')->where('print_job_id', $id)->first();
        $this->assertSame(hash('sha256', $observation->document), $observation->content_hash);
        $this->assertStringContainsString('raw_sha256', $observation->document);
        $raw = DB::table('print_raw_responses')->where('id', $observation->raw_response_id)->first();
        $this->assertSame($raw->content_hash, hash('sha256', Crypt::decryptString($raw->payload)));
        $this->assertStringNotContainsString('ipp://192.0.2.10', $raw->payload);
        $before = DB::table('print_events')->count();
        app(Printing::class)->poll($id);
        $this->assertSame($before, DB::table('print_events')->count());
    }

    public function test_manual_confirmation_during_status_io_retains_the_observation_without_overwriting_manual_state(): void
    {
        [$actor, $printer, $id] = $this->accepted();
        $this->app->instance(PrinterBackend::class, new class($actor, $id) extends PrinterBackend
        {
            public function __construct(private User $actor, private string $id) {}

            public function status(array $printer, int $jobId, string $name): array
            {
                $result = parent::status($printer, $jobId, $name);
                app(Printing::class)->confirm($this->actor, $this->id, 'Physically inspected during the status request.');

                return $result;
            }
        });
        app(Printing::class)->poll($id);
        $this->assertSame('manually_confirmed', DB::table('print_jobs')->where('id', $id)->value('state'));
        $this->assertSame(1, DB::table('print_observations')->where('print_job_id', $id)->count());
        $this->assertSame(1, DB::table('print_raw_responses')->count());
    }

    public function test_accepted_never_completes_times_out_without_resubmitting_and_manual_confirmation_is_attributed(): void
    {
        [$actor, $printer, $id] = $this->accepted('stalled');
        app(Printing::class)->poll($id);
        $this->assertSame('accepted', DB::table('print_jobs')->where('id', $id)->value('state'));
        Carbon::setTestNow(now()->addHours(2));
        app(Printing::class)->enqueue();
        $this->assertSame('timed_out', DB::table('print_jobs')->where('id', $id)->value('state'));
        $this->assertSame($id, app(Printing::class)->request($actor, $printer, null));
        app(Printing::class)->confirm($actor, $id, 'Inspected the printed test page.');
        $this->assertSame('manually_confirmed', DB::table('print_jobs')->where('id', $id)->value('state'));
        $this->assertStringContainsString('Inspected the printed test page.', DB::table('print_events')->where('print_job_id', $id)->orderByDesc('id')->value('document'));
        $this->assertStringNotContainsString('Inspected the printed test page.', json_encode(app(Printing::class)->diagnostics($actor, $id)));
    }

    public function test_status_retry_preserves_live_state_and_remaining_completion_window(): void
    {
        foreach (['stalled' => 'accepted', 'processing' => 'processing'] as $scenario => $expected) {
            [$actor, $printer, $id] = $this->accepted($scenario);
            app(Printing::class)->poll($id);
            $deadline = DB::table('print_jobs')->where('id', $id)->value('completion_deadline');
            app(Printing::class)->retryStatus($actor, $id);
            $this->assertSame($expected, DB::table('print_jobs')->where('id', $id)->value('state'));
            $this->assertSame($deadline, DB::table('print_jobs')->where('id', $id)->value('completion_deadline'));
            Queue::assertPushed(CheckPrint::class, fn ($job) => $job->jobId === $id);
            Carbon::setTestNow(now()->addMinutes(6));
            app(Printing::class)->enqueue();
            $this->assertSame($expected, DB::table('print_jobs')->where('id', $id)->value('state'));
        }
    }

    public function test_status_retry_extends_recovery_without_shortening_an_existing_deadline(): void
    {
        Carbon::setTestNow(now()->startOfSecond());
        [$actor, $printer, $id] = $this->accepted('missing');
        app(Printing::class)->poll($id);
        $deadline = DB::table('print_jobs')->where('id', $id)->value('completion_deadline');
        app(Printing::class)->retryStatus($actor, $id);
        $this->assertSame($deadline, DB::table('print_jobs')->where('id', $id)->value('completion_deadline'));
        Carbon::setTestNow(now()->addHour());
        app(Printing::class)->enqueue();
        $this->assertSame('timed_out', DB::table('print_jobs')->where('id', $id)->value('state'));
        app(Printing::class)->retryStatus($actor, $id);
        $this->assertSame('unknown', DB::table('print_jobs')->where('id', $id)->value('state'));
        $this->assertSame(now()->addMinutes(5)->format('Y-m-d H:i:s.v'), DB::table('print_jobs')->where('id', $id)->value('completion_deadline'));
        $this->assertSame(1, DB::table('print_events')->where('print_job_id', $id)->where('document->state', 'submitting')->count());
    }

    public function test_confirmation_rejects_missing_and_unsubmitted_jobs_without_changing_history(): void
    {
        $actor = $this->operator(true);
        $printer = app(Printing::class)->configure($actor, ['name' => 'Synthetic', 'backend' => 'replay', 'uri' => 'ipp://192.0.2.10:631/ipp/print', 'replay_scenario' => 'ready']);
        $id = app(Printing::class)->request($actor, $printer, null);
        foreach (['requested', 'submitting', null] as $state) {
            if ($state === 'submitting') {
                DB::table('print_jobs')->where('id', $id)->update(['state' => $state]);
            }
            $events = DB::table('print_events')->count();
            Livewire::actingAs($actor)->test(Printers::class)->set('reason', 'Inspected the physical page.')->call('confirm', $state === null ? (string) Str::ulid() : $id)->assertStatus($state === null ? 404 : 422);
            $this->assertSame($events, DB::table('print_events')->count());
            $this->assertSame($state ?? 'submitting', DB::table('print_jobs')->where('id', $id)->value('state'));
        }
    }

    public function test_confirmation_preserves_completed_and_already_confirmed_outcomes(): void
    {
        foreach (['ready' => 'completed', 'stalled' => 'manually_confirmed'] as $scenario => $expected) {
            [$actor, $printer, $id] = $this->accepted($scenario);
            if ($expected === 'completed') {
                app(Printing::class)->poll($id);
            } else {
                app(Printing::class)->confirm($actor, $id, 'Inspected the physical page.');
            }
            $events = DB::table('print_events')->where('print_job_id', $id)->count();
            app(Printing::class)->confirm($actor, $id, 'Repeated physical confirmation.');
            $this->assertSame($expected, DB::table('print_jobs')->where('id', $id)->value('state'));
            $this->assertSame($events, DB::table('print_events')->where('print_job_id', $id)->count());
        }
    }

    public function test_timeout_waits_for_inflight_status_and_expired_claims_still_time_out(): void
    {
        foreach (['ready' => 'completed', 'aborted' => 'failed', 'canceled' => 'canceled'] as $scenario => $expected) {
            [$actor, $printer, $id] = $this->accepted($scenario);
            DB::table('print_jobs')->where('id', $id)->update(['completion_deadline' => now()->addSecond()]);
            $this->app->instance(PrinterBackend::class, new class extends PrinterBackend
            {
                public function status(array $printer, int $jobId, string $name): array
                {
                    Carbon::setTestNow(now()->addSeconds(2));
                    app(Printing::class)->enqueue();

                    return parent::status($printer, $jobId, $name);
                }
            });
            app(Printing::class)->poll($id);
            $this->assertSame($expected, DB::table('print_jobs')->where('id', $id)->value('state'));
            $this->assertSame(1, DB::table('print_observations')->where('print_job_id', $id)->count());
        }
        [$actor, $printer, $id] = $this->accepted('stalled');
        DB::table('print_jobs')->where('id', $id)->update(['completion_deadline' => now()->subMinute(), 'poll_token' => (string) Str::uuid(), 'poll_deadline' => now()->subSecond()]);
        app(Printing::class)->enqueue();
        $this->assertSame('timed_out', DB::table('print_jobs')->where('id', $id)->value('state'));
    }

    public function test_cancellation_preserves_a_terminal_status_recorded_during_io_and_allows_manual_confirmation(): void
    {
        foreach (['aborted' => 'failed', 'canceled' => 'canceled'] as $scenario => $expected) {
            [$actor, $printer, $id] = $this->accepted($scenario);
            $this->app->instance(PrinterBackend::class, new class($id) extends PrinterBackend
            {
                public function __construct(private string $id) {}

                public function cancel(array $printer, int $jobId, string $name): void
                {
                    app(Printing::class)->poll($this->id);
                }
            });
            app(Printing::class)->cancel($actor, $id, 'Cancel the outstanding page.');
            $this->assertSame($expected, DB::table('print_jobs')->where('id', $id)->value('state'));
            app(Printing::class)->confirm($actor, $id, 'Inspected the physical page.');
            $this->assertSame('manually_confirmed', DB::table('print_jobs')->where('id', $id)->value('state'));
        }
    }

    public function test_scheduler_rechecks_terminal_states_after_loading_an_overdue_job(): void
    {
        foreach (['aborted' => 'failed', 'canceled' => 'canceled'] as $scenario => $expected) {
            [$actor, $printer, $id] = $this->accepted($scenario);
            Carbon::setTestNow(now()->addHours(2));
            $race = (object) ['armed' => true];
            DB::listen(function ($query) use ($race, $id): void {
                if ($race->armed && str_contains($query->sql, 'from `print_jobs`') && str_contains($query->sql, '`external_job_id` is not null')) {
                    $race->armed = false;
                    app(Printing::class)->poll($id);
                }
            });
            app(Printing::class)->enqueue();
            $this->assertFalse($race->armed);
            $this->assertSame($expected, DB::table('print_jobs')->where('id', $id)->value('state'));
        }
    }

    public function test_missing_or_reused_job_identity_remains_unknown_and_cancel_requires_status_evidence(): void
    {
        foreach (['missing', 'restarted'] as $scenario) {
            [$actor, $printer, $id] = $this->accepted($scenario);
            app(Printing::class)->poll($id);
            $this->assertSame('unknown', DB::table('print_jobs')->where('id', $id)->value('state'));
        }
        [$actor, $printer, $id] = $this->accepted('stalled');
        app(Printing::class)->cancel($actor, $id, 'Stop this test page.');
        $this->assertNotSame('canceled', DB::table('print_jobs')->where('id', $id)->value('state'));
    }

    public function test_explicit_reprint_is_linked_idempotent_and_preserves_prior_attempt(): void
    {
        [$actor, $printer, $id] = $this->accepted('stalled');
        $token = (string) Str::uuid();
        $copy = app(Printing::class)->reprint($actor, $id, $printer, 'Physical page is missing.', $token);
        $this->assertNotSame($id, $copy);
        $this->assertSame($copy, app(Printing::class)->reprint($actor, $id, $printer, 'Physical page is missing.', $token));
        $this->assertSame($id, DB::table('print_jobs')->where('id', $copy)->value('parent_id'));
        $this->assertSame('accepted', DB::table('print_jobs')->where('id', $id)->value('state'));
        $this->assertSame(2, DB::table('print_jobs')->count());
    }

    public function test_independent_workers_cannot_duplicate_a_request_or_its_submission(): void
    {
        $actor = $this->operator(true);
        $printer = app(Printing::class)->configure($actor, ['name' => 'Concurrent synthetic', 'backend' => 'replay', 'uri' => 'ipp://192.0.2.10:631/ipp/print', 'replay_scenario' => 'ready']);
        $ids = $this->concurrentPrints(['request', (string) $actor->getKey(), $printer]);
        $this->assertSame($ids[0], $ids[1]);
        $this->assertSame(1, DB::table('print_jobs')->count());
        $this->concurrentPrints(['submit', $ids[0]]);
        $this->assertSame('accepted', DB::table('print_jobs')->value('state'));
        $this->assertSame(1, DB::table('print_events')->where('document->state', 'submitting')->count());
    }

    private function concurrentPrints(array $arguments): array
    {
        $processes = [];
        $inputs = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $input = new InputStream;
                $process = new Process([PHP_BINARY, base_path('tests/Fixtures/print-concurrency.php'), ...$arguments]);
                $process->setInput($input)->setTimeout(15)->start();
                $processes[] = $process;
                $inputs[] = $input;
            }
            foreach ($processes as $process) {
                while ($process->isRunning() && ! str_contains($process->getOutput(), "ready\n")) {
                    $process->checkTimeout();
                    usleep(1000);
                }
                $this->assertStringContainsString("ready\n", $process->getOutput(), $process->getErrorOutput());
            }
            foreach ($inputs as $input) {
                $input->write("go\n");
                $input->close();
            }
            $ids = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $lines = explode("\n", trim($process->getOutput()));
                $ids[] = end($lines);
            }

            return $ids;
        } finally {
            foreach ($inputs as $input) {
                $input->close();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
        }
    }
}
