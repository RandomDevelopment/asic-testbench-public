<?php

namespace Tests\Unit;

use App\Application\Reports;
use App\Domain\ReportData;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReportFixtures;

class ReportPersistenceTest extends TestCase
{
    use ReportFixtures;

    public function test_issuance_keeps_milliseconds_through_real_mariadb_bindings_without_a_database(): void
    {
        $connection = new class(fn () => throw new \LogicException('No database access permitted')) extends MariaDbConnection
        {
            public function escape($value, $binary = false): string
            {
                return '?';
            }
        };
        DB::swap($connection);
        try {
            $reports = new class extends Reports
            {
                public function save(array $data): void
                {
                    $this->append($data, 'initial');
                }
            };
            $data = $this->reportData();
            $data['issued_at'] = '2026-10-15T06:00:00.123Z';
            $queries = $connection->pretend(fn () => $reports->save($data));
            $bindings = $connection->prepareBindings($queries[0]['bindings']);
            $this->assertContains('2026-10-15 06:00:00.123', $bindings);
        } finally {
            DB::clearResolvedInstance('db');
        }
    }

    public function test_supported_legacy_profile_without_policy_version_can_report_an_abort(): void
    {
        $data = $this->reportData('ABORTED');
        $data['profile']['schema_version'] = '1';
        $data['profile']['test_policy'] = ['duration_seconds' => 1800];
        $data['evaluation'] = ReportData::field(null, 'unavailable');
        ReportData::validate($data);
        $this->assertSame(['state' => 'unavailable', 'value' => null], ReportData::project($data, 'customer')['profile']['test_version']);
    }
}
