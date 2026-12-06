<?php

namespace Tests\Unit;

use App\Domain\ObservationDiagnosticPolicy;
use PHPUnit\Framework\TestCase;

class ObservationDiagnosticPolicyTest extends TestCase
{
    public function test_faults_filters_structured_messages_by_severity_and_preserves_legacy_strings(): void
    {
        $advisoryPolicy = new ObservationDiagnosticPolicy;
        $advisoryFaults = $advisoryPolicy->faults((object) [
            'messages' => [
                (object) ['severity' => 'Info', 'message' => 'Miner started'],
                (object) ['severity' => 'Warning', 'message' => 'Fan speed low'],
            ],
        ]);
        self::assertSame([], $advisoryFaults);
        self::assertSame(0, $advisoryPolicy->omittedFields());

        $mixedPolicy = new ObservationDiagnosticPolicy;
        $mixedFaults = $mixedPolicy->faults((object) [
            'messages' => [
                (object) ['severity' => 'Info', 'message' => 'Miner started'],
                (object) ['severity' => 'Error', 'message' => 'Failed to detect ASIC chips'],
                (object) ['severity' => 'Critical', 'message' => 'Vendor internal alarm'],
                (object) ['message' => 'Unclassified banner'],
            ],
        ]);
        self::assertSame(['Failed to detect ASIC chips', 'unrecognized_fault'], $mixedFaults);
        self::assertSame(1, $mixedPolicy->omittedFields());

        $legacyPolicy = new ObservationDiagnosticPolicy;
        $legacyFaults = $legacyPolicy->faults((object) [
            'messages' => ['Firmware reported a critical error'],
            'faults' => ['Unlisted legacy fault'],
        ]);
        self::assertSame(['unrecognized_fault', 'Firmware reported a critical error'], $legacyFaults);
        self::assertSame(1, $legacyPolicy->omittedFields());
    }
}
