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
        yield 'archived ASIC.rs wrapper payload' => ['{"make":"Bitmain","model":"Antminer S21","firmware":"Stock","firmware_version":"FR-1.12(251009-S21)","control_board":"synthetic-board"}', 'asicrs', 'confirmed', 'stock'];
        yield 'wrapper product version without family' => ['{"make":"Bitmain","model":"Antminer S21","firmware":null,"firmware_version":"FR-1.12(251009-S21)","control_board":null}', 'asicrs', 'probable', 'stock'];
        yield 'system info explicit stock' => ['{"fw_name":"Bitmain","minertype":"Antminer S21","system_filesystem_version":"FR-1.12(251009-S21)"}', 'bitmain-system-info', 'confirmed', 'stock'];
        yield 'system info stock S19j Pro display name' => ['{"fw_name":"Bitmain","minertype":"Antminer S19j Pro","system_filesystem_version":"FR-1.12(251009-S19jPro)"}', 'bitmain-system-info', 'confirmed', 'stock'];
        yield 'stock label without version' => ['{"firmware":"Stock"}', 'asicrs', 'probable', 'stock'];
        yield 'stock product version without family' => ['{"manufacturer":"Bitmain","minertype":"Antminer S21","system_filesystem_version":"FR-1.12(251009-S21)"}', 'bitmain-system-info', 'probable', 'stock'];
        yield 'hardware identity alone' => ['{"make":"Bitmain","model":"Antminer S21"}', 'asicrs', 'unknown', null];
        yield 'aftermarket on Bitmain hardware' => ['{"make":"Bitmain","model":"Antminer S21","firmware":"VNish","firmware_version":"1.2.3"}', 'asicrs', 'unsupported', null];
        yield 'Braiins on Bitmain hardware' => ['{"make":"Bitmain","model":"Antminer S21","firmware":"Braiins OS"}', 'asicrs', 'unsupported', null];
        yield 'LuxOS lookalike' => ['{"firmware":"Stock","firmware_version":"FR-1.12(251009-S21)","fw_name":"LuxOS"}', 'asicrs', 'conflicting', null];
        yield 'MegaMiner build contradicts stock' => ['{"fw_name":"stock","build_name":"MegaMiner","system_filesystem_version":"FR-1.12(251009-S21)"}', 'bitmain-system-info', 'conflicting', null];
        yield 'version contradicts stock' => ['{"firmware":"Stock","firmware_version":"vnish-1.2.3"}', 'asicrs', 'conflicting', null];
        yield 'unknown firmware label' => ['{"firmware":"custom"}', 'asicrs', 'unsupported', null];
        yield 'unknown family contradicts an alias' => ['{"firmware":"custom","fw_name":"Stock","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'conflicting', null];
        yield 'unknown alias contradicts stock' => ['{"firmware":"Stock","firmware_family":"custom","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'conflicting', null];
        yield 'false family does not disappear' => ['{"firmware":false,"fw_name":"Stock","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'unknown', null];
        yield 'unrecognized version' => ['{"firmware":"Stock","firmware_version":"2026-10-21"}', 'asicrs', 'unsupported', null];
        yield 'malformed product version' => ['{"firmware":"Stock","firmware_version":"FR-1.12(251009-S21"}', 'asicrs', 'unsupported', null];
        yield 'contradictory model' => ['{"firmware":"Stock","model":"Antminer S19","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'conflicting', null];
        yield 'contradictory manufacturer' => ['{"firmware":"Stock","make":"other","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'conflicting', null];
        yield 'upstream response is not the saved wrapper' => ['{"device_info":{"make":"Bitmain","model":"Antminer S21","firmware":"Stock"},"firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'unknown', null];
        yield 'empty response' => ['{}', 'asicrs', 'unknown', null];
        yield 'missing and false differ' => ['{"firmware":false,"firmware_version":false}', 'asicrs', 'unknown', null];
        yield 'version type is not coerced' => ['{"firmware":"Stock","firmware_version":123}', 'asicrs', 'unknown', null];
        yield 'malformed JSON' => ['{', 'asicrs', 'unknown', null];
        yield 'array is not an object' => ['[]', 'asicrs', 'unknown', null];
        yield 'duplicate key' => ['{"firmware":"VNish","firmware":"Stock","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'unknown', null];
        yield 'escaped duplicate key' => ['{"firmware":"VNish","\\u0066irmware":"Stock","firmware_version":"FR-1.12(251009-S21)"}', 'asicrs', 'unknown', null];
        yield 'oversized payload' => [str_repeat(' ', 65537), 'asicrs', 'unknown', null];
    }

    public function test_raw_fields_paths_and_upstream_parser_are_retained_without_reinterpreting_the_board(): void
    {
        $json = '{"make":"Bitmain","model":"Antminer S21","firmware":"Stock","firmware_version":"FR-1.12(251009-S21)","control_board":{"name":"synthetic-board"}}';
        $result = StockFirmwareDetection::parse($json, $this->artifact($json));
        $this->assertSame('FR-1.12(251009-S21)', $result['version']);
        $this->assertSame('Antminer S21', $result['model']);
        $this->assertSame('synthetic-board', $result['control_board']);
        $this->assertSame('$.control_board.name', $result['fields']['control_board']['path']);
        $this->assertSame('Stock', $result['fields']['family']['raw']);
        $this->assertSame('saved-observation-1.0', $result['evidence']['parser_version']);
        $this->assertSame($result, StockFirmwareDetection::parse($json, $this->artifact($json)));
    }

    public function test_archived_wrapper_fields_are_retained_at_their_root_paths(): void
    {
        $json = '{"ip":"192.0.2.1","mac":"02:00:00:00:00:01","serial_number":"synthetic-serial","make":"Bitmain","model":"Antminer S21","firmware":"Stock","firmware_version":"FR-1.12(251009-S21)","control_board":"synthetic-board"}';
        $result = StockFirmwareDetection::parse($json, $this->artifact($json));
        $this->assertSame('confirmed', $result['confidence']);
        $this->assertSame('Antminer S21', $result['model']);
        $this->assertSame('synthetic-board', $result['control_board']);
        $this->assertSame('$.firmware', $result['fields']['family']['path']);
        $this->assertSame('$.model', $result['fields']['model']['path']);
        $this->assertSame('$.control_board', $result['fields']['control_board']['path']);
        $this->assertSame('Bitmain', $result['fields']['make']['raw']);
    }

    public function test_false_is_retained_as_malformed_instead_of_unknown(): void
    {
        $json = '{"firmware":false}';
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
        $json = '{"firmware":"Stock","firmware_version":"FR-1.12(251009-S21)"}';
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
