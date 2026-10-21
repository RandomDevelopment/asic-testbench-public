<?php

namespace Tests\Unit;

use App\Domain\StockFirmwareDetection;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StockFirmwareDetectionTest extends TestCase
{
    #[DataProvider('observations')]
    public function test_synthetic_golden_observations(string $json, string $format, string $confidence, ?string $family): void
    {
        $artifact = $this->artifact($json);
        $result = StockFirmwareDetection::parse($json, $artifact, $format);
        $this->assertSame($confidence, $result['confidence']);
        $this->assertSame($family, $result['family']);
        $this->assertSame('unverified', $result['compatibility']);
        $this->assertSame($artifact, $result['evidence']);
        $this->assertSame(StockFirmwareDetection::PARSER, $result['parser_version']);
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function observations(): iterable
    {
        yield 'explicit stock with product version' => ['{"device_info":{"make":"Bitmain","model":"Antminer S21","firmware":"Stock"},"firmware_version":"FR-1.12(251009-S21)","control_board_version":{"name":"synthetic-board"}}', 'asicrs', 'confirmed', 'stock'];
        yield 'system info explicit stock' => ['{"fw_name":"Bitmain","minertype":"Antminer S21","system_filesystem_version":"FR-1.12(251009-S21)"}', 'bitmain-system-info', 'confirmed', 'stock'];
        yield 'stock label without version' => ['{"device_info":{"firmware":"Stock"}}', 'asicrs', 'probable', 'stock'];
        yield 'stock product version without family' => ['{"manufacturer":"Bitmain","minertype":"Antminer S21","system_filesystem_version":"FR-1.12(251009-S21)"}', 'bitmain-system-info', 'probable', 'stock'];
        yield 'hardware identity alone' => ['{"device_info":{"make":"Bitmain","model":"Antminer S21"}}', 'asicrs', 'unknown', null];
        yield 'aftermarket on Bitmain hardware' => ['{"device_info":{"make":"Bitmain","model":"Antminer S21","firmware":"VNish"},"firmware_version":"1.2.3"}', 'asicrs', 'unsupported', null];
        yield 'Braiins on Bitmain hardware' => ['{"device_info":{"make":"Bitmain","model":"Antminer S21","firmware":"Braiins OS"}}', 'asicrs', 'unsupported', null];
        yield 'LuxOS lookalike' => ['{"device_info":{"firmware":"Stock"},"firmware_version":"FR-1.12(251009-S21)","fw_name":"LuxOS"}', 'asicrs', 'conflicting', null];
        yield 'MegaMiner build contradicts stock' => ['{"fw_name":"stock","build_name":"MegaMiner","system_filesystem_version":"FR-1.12(251009-S21)"}', 'bitmain-system-info', 'conflicting', null];
        yield 'version contradicts stock' => ['{"device_info":{"firmware":"Stock"},"firmware_version":"vnish-1.2.3"}', 'asicrs', 'conflicting', null];
        yield 'unknown firmware label' => ['{"device_info":{"firmware":"custom"}}', 'asicrs', 'unsupported', null];
        yield 'unknown family contradicts an alias' => ['{"device_info":{"firmware":"custom"},"fw_name":"Stock","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'conflicting', null];
        yield 'unknown alias contradicts stock' => ['{"device_info":{"firmware":"Stock"},"firmware_family":"custom","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'conflicting', null];
        yield 'malformed parent does not disappear' => ['{"device_info":false,"fw_name":"Stock","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'unknown', null];
        yield 'unrecognized version' => ['{"device_info":{"firmware":"Stock"},"firmware_version":"2026-10-21"}', 'asicrs', 'unsupported', null];
        yield 'malformed product version' => ['{"device_info":{"firmware":"Stock"},"firmware_version":"FR-1.12(251009-S21"}', 'asicrs', 'unsupported', null];
        yield 'contradictory model' => ['{"device_info":{"firmware":"Stock","model":"Antminer S19"},"firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'conflicting', null];
        yield 'contradictory manufacturer' => ['{"device_info":{"firmware":"Stock","make":"other"},"firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'conflicting', null];
        yield 'empty response' => ['{}', 'asicrs', 'unknown', null];
        yield 'missing and false differ' => ['{"device_info":{"firmware":false},"firmware_version":false}', 'asicrs', 'unknown', null];
        yield 'version type is not coerced' => ['{"device_info":{"firmware":"Stock"},"firmware_version":123}', 'asicrs', 'unknown', null];
        yield 'malformed JSON' => ['{', 'asicrs', 'unknown', null];
        yield 'array is not an object' => ['[]', 'asicrs', 'unknown', null];
        yield 'duplicate key' => ['{"device_info":{"firmware":"VNish","firmware":"Stock"},"firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'unknown', null];
        yield 'escaped duplicate key' => ['{"device_info":{"firmware":"VNish","\\u0066irmware":"Stock"},"firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'unknown', null];
        yield 'oversized payload' => [str_repeat(' ', 65537), 'asicrs', 'unknown', null];
    }

    public function test_raw_fields_paths_and_upstream_parser_are_retained_without_reinterpreting_the_board(): void
    {
        $json = '{"device_info":{"make":"Bitmain","model":"Antminer S21","firmware":"Stock"},"firmware_version":"FR-1.12(251009-S21)","control_board_version":{"name":"synthetic-board"}}';
        $result = StockFirmwareDetection::parse($json, $this->artifact($json));
        $this->assertSame('FR-1.12(251009-S21)', $result['version']);
        $this->assertSame('Antminer S21', $result['model']);
        $this->assertSame('synthetic-board', $result['control_board']);
        $this->assertSame('$.control_board_version.name', $result['fields']['control_board']['path']);
        $this->assertSame('Stock', $result['fields']['family']['raw']);
        $this->assertSame('saved-observation-1.0', $result['evidence']['parser_version']);
        $this->assertSame($result, StockFirmwareDetection::parse($json, $this->artifact($json)));
    }

    public function test_false_is_retained_as_malformed_instead_of_unknown(): void
    {
        $json = '{"device_info":{"firmware":false}}';
        $result = StockFirmwareDetection::parse($json, $this->artifact($json));
        $this->assertFalse($result['fields']['family']['raw']);
        $this->assertSame('malformed', $result['fields']['family']['state']);
        $this->assertNull($result['fields']['version']['raw']);
        $this->assertSame('unknown', $result['fields']['version']['state']);
    }

    public function test_hash_mismatch_cannot_supply_detection_evidence(): void
    {
        $this->expectException(InvalidArgumentException::class);
        StockFirmwareDetection::parse('{"firmware_version":"tampered"}', $this->artifact('{}'));
    }

    public function test_sanitized_capture_provenance_does_not_establish_compatibility(): void
    {
        $json = '{"device_info":{"firmware":"Stock"},"firmware_version":"FR-1.12(251009-S21)"}';
        $artifact = array_replace($this->artifact($json), ['source_class' => 'sanitized-capture']);
        $result = StockFirmwareDetection::parse($json, $artifact);
        $this->assertSame('sanitized-capture', $result['evidence']['source_class']);
        $this->assertSame('confirmed', $result['confidence']);
        $this->assertSame('unverified', $result['compatibility']);
    }

    public function test_unsupported_format_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        StockFirmwareDetection::parse('{}', $this->artifact('{}'), 'future-agent');
    }

    public function test_invalid_provenance_is_rejected(): void
    {
        foreach ([['source_class' => 'live'], ['sha256' => 'bad'], ['ref' => 'https://private.invalid'], ['parser_version' => ''], ['extra' => true]] as $change) {
            try {
                StockFirmwareDetection::parse('{}', array_replace($this->artifact('{}'), $change));
                $this->fail('Invalid provenance was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array<string, string> */
    private function artifact(string $json): array
    {
        return ['ref' => 'synthetic/stock-observation', 'sha256' => hash('sha256', $json), 'source_class' => 'synthetic', 'parser_version' => 'saved-observation-1.0'];
    }
}
