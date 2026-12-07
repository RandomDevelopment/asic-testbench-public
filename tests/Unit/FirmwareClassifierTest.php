<?php

namespace Tests\Unit;

use App\Domain\FirmwareClassifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FirmwareClassifierTest extends TestCase
{
    #[DataProvider('observations')]
    public function test_saved_evidence_has_explicit_family_brand_and_confidence(array $data, string $format, ?string $family, ?string $distributor, string $confidence): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $result = FirmwareClassifier::parse($json, $this->artifact($json), $format);
        $this->assertSame($family, $result['family']);
        $this->assertSame($distributor, $result['distributor']);
        $this->assertSame($confidence, $result['confidence']);
        $this->assertSame('unverified', $result['compatibility']);
        $this->assertFalse($result['transition_authorized']);
        $this->assertSame($this->artifact($json), $result['evidence']);
    }

    public static function observations(): iterable
    {
        yield 'stock' => [['make' => 'Bitmain', 'model' => 'Antminer S21', 'firmware' => 'Stock', 'firmware_version' => 'FR-1.12(251009-S21)'], 'asicrs', 'stock', null, 'confirmed'];
        yield 'stock system-info' => [['fw_name' => 'stock', 'minertype' => 'Antminer S21', 'system_filesystem_version' => 'FR-1.12(251009-S21)'], 'bitmain-system-info', 'stock', null, 'confirmed'];
        yield 'stock system-info alias alone' => [['firmware' => 'stock', 'minertype' => 'Antminer S21', 'system_filesystem_version' => 'FR-1.12(251009-S21)'], 'bitmain-system-info', null, null, 'unknown'];
        yield 'stock wrapper without family' => [['make' => 'Bitmain', 'model' => 'Antminer S21', 'firmware' => null, 'firmware_version' => 'FR-1.12(251009-S21)'], 'asicrs', 'stock', null, 'probable'];
        yield 'stock system-info without family' => [['manufacturer' => 'Bitmain', 'minertype' => 'Antminer S21', 'system_filesystem_version' => 'FR-1.12(251009-S21)'], 'bitmain-system-info', 'stock', null, 'probable'];
        yield 'stock wrapper model conflict without family' => [['make' => 'Bitmain', 'model' => 'Antminer S19', 'firmware_version' => 'FR-1.12(251009-S21)'], 'asicrs', null, null, 'conflicting'];
        yield 'stock system-info model conflict without family' => [['manufacturer' => 'Bitmain', 'minertype' => 'Antminer S19', 'system_filesystem_version' => 'FR-1.12(251009-S21)'], 'bitmain-system-info', null, null, 'conflicting'];
        yield 'manufacturer alone is not stock evidence' => [['make' => 'Bitmain', 'model' => 'Antminer S21'], 'asicrs', null, null, 'unknown'];
        yield 'VNish format does not borrow a stock version field' => [['make' => 'Bitmain', 'model' => 'Antminer S21', 'firmware_version' => 'FR-1.12(251009-S21)', 'fw_version' => '1.2.3'], 'vnish-info', null, null, 'unknown'];
        yield 'stock claim in VNish format with invalid authoritative version' => [['fw_name' => 'stock', 'fw_version' => 'next', 'firmware_version' => 'FR-1.12(251009-S21)', 'model' => 'Antminer S21'], 'vnish-info', 'stock', null, 'unsupported'];
        yield 'stock claim in VNish format without authoritative version' => [['fw_name' => 'stock', 'firmware_version' => 'FR-1.12(251009-S21)', 'model' => 'Antminer S21'], 'vnish-info', 'stock', null, 'unsupported'];
        yield 'stock claim in VNish format with stock version' => [['fw_name' => 'stock', 'fw_version' => 'FR-1.12(251009-S21)', 'model' => 'Antminer S21'], 'vnish-info', 'stock', null, 'unsupported'];
        yield 'generic VNish' => [['firmware' => 'VNish', 'firmware_version' => '1.2.3'], 'asicrs', 'vnish', null, 'confirmed'];
        yield 'Braiins' => [['firmware' => 'Braiins OS', 'firmware_version' => '24.1.0'], 'asicrs', 'braiins', null, 'confirmed'];
        yield 'LuxOS' => [['firmware' => 'LuxOS', 'firmware_version' => '2026.10.1'], 'asicrs', 'luxos', null, 'confirmed'];
        yield 'MegaMiner VNish' => [['fw_name' => 'vnish', 'fw_version' => '1.2.3', 'build_name' => 'MegaMiner', 'model' => 'S21', 'platform' => 'synthetic-board'], 'vnish-info', 'vnish', 'megaminer', 'confirmed'];
        yield 'other VNish distributor' => [['fw_name' => 'VNish', 'fw_version' => '1.2.3', 'build_name' => 'Synthetic reseller'], 'vnish-info', 'vnish', 'Synthetic reseller', 'confirmed'];
        yield 'missing version' => [['fw_name' => 'vnish', 'build_name' => 'MegaMiner'], 'vnish-info', 'vnish', null, 'probable'];
        yield 'no brand' => [['fw_name' => 'vnish', 'fw_version' => '1.2.3'], 'vnish-info', 'vnish', null, 'confirmed'];
        yield 'brand alone' => [['build_name' => 'MegaMiner', 'fw_version' => '1.2.3'], 'vnish-info', null, null, 'unknown'];
        yield 'spoofed brand substring' => [['fw_name' => 'vnish', 'fw_version' => '1.2.3', 'build_name' => 'NotMegaMiner'], 'vnish-info', 'vnish', 'NotMegaMiner', 'confirmed'];
        yield 'brand label is not family' => [['firmware' => 'MegaMiner', 'firmware_version' => '1.2.3'], 'asicrs', null, null, 'unknown'];
        yield 'composite brand is not a signature' => [['firmware' => 'MegaMiner VNish', 'firmware_version' => '1.2.3'], 'asicrs', null, null, 'unknown'];
        yield 'contradictory family labels' => [['firmware' => 'Braiins OS', 'fw_name' => 'vnish', 'firmware_version' => '1.2.3'], 'asicrs', null, null, 'conflicting'];
        yield 'contradictory unknown label' => [['firmware' => 'custom', 'fw_name' => 'vnish', 'firmware_version' => '1.2.3'], 'asicrs', null, null, 'conflicting'];
        yield 'stock versus aftermarket' => [['firmware' => 'Stock', 'fw_name' => 'vnish', 'firmware_version' => 'FR-1.12(251009-S21)'], 'asicrs', null, null, 'conflicting'];
        yield 'brand mismatch' => [['fw_name' => 'vnish', 'fw_version' => '1.2.3', 'build_name' => 'MegaMiner', 'distributor' => 'Other'], 'vnish-info', null, null, 'conflicting'];
        yield 'unsupported version' => [['fw_name' => 'vnish', 'fw_version' => 'next', 'build_name' => 'MegaMiner'], 'vnish-info', 'vnish', null, 'unsupported'];
        yield 'version zero' => [['firmware' => 'LuxOS', 'firmware_version' => '0.0.0'], 'asicrs', 'luxos', null, 'confirmed'];
        yield 'false firmware' => [['firmware' => false, 'firmware_version' => '1.2.3'], 'asicrs', null, null, 'unknown'];
        yield 'false version' => [['firmware' => 'VNish', 'firmware_version' => false], 'asicrs', null, null, 'unknown'];
        yield 'malformed board' => [['fw_name' => 'vnish', 'fw_version' => '1.2.3', 'platform' => false], 'vnish-info', null, null, 'unknown'];
        yield 'normalized observation' => [['firmware_family' => 'braiins', 'firmware_version' => '24.1.0', 'model' => 'S21'], 'observation', 'braiins', null, 'confirmed'];
        yield 'normalized branding remains unverified' => [['firmware_family' => 'vnish', 'firmware_version' => '1.2.3', 'build_name' => 'MegaMiner'], 'observation', 'vnish', null, 'confirmed'];
        yield 'no guessing from model performance or filename' => [['model' => 'Antminer S21', 'hashrate' => 200, 'filename' => 'megaminer-vnish.bin', 'expected_firmware' => 'vnish'], 'asicrs', null, null, 'unknown'];
    }

    public function test_values_paths_and_parser_versions_retain_their_sources(): void
    {
        $json = '{"fw_name":"vnish","fw_version":"1.2.3","build_name":"MegaMiner","model":"S21","platform":"synthetic-board"}';
        $result = FirmwareClassifier::parse($json, $this->artifact($json), 'vnish-info');
        $this->assertSame('firmware-classifier-1.2', $result['parser_version']);
        $this->assertSame('$.fw_version', $result['fields']['version']['path']);
        $this->assertSame('MegaMiner', $result['fields']['build_name']['raw']);
        $this->assertSame('synthetic-board', $result['control_board']);
        $this->assertSame('S21', $result['model']);
        $this->assertSame($result, FirmwareClassifier::parse($json, $this->artifact($json), 'vnish-info'));
    }

    public function test_malformed_and_duplicate_keys_cannot_confirm_firmware(): void
    {
        foreach (['<html>VNish</html>', '[]', '{"fw_name":"vnish","fw_name":"stock"}', '{"fw_name":"vnish","\\u0066w_name":"stock"}', str_repeat(' ', 65537)] as $json) {
            $result = FirmwareClassifier::parse($json, $this->artifact($json), 'vnish-info');
            $this->assertSame('unknown', $result['confidence']);
            $this->assertNull($result['family']);
            $this->assertContains('malformed_payload', $result['warnings']);
        }
    }

    public function test_integrity_failure_does_not_become_a_successful_classification(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FirmwareClassifier::parse('{}', $this->artifact('{"firmware":"VNish"}'));
    }

    public function test_unknown_formats_fail_closed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FirmwareClassifier::parse('{}', $this->artifact('{}'), 'future-adapter');
    }

    private function artifact(string $json): array
    {
        return ['ref' => 'synthetic/firmware-source', 'sha256' => hash('sha256', $json), 'source_class' => 'synthetic', 'parser_version' => 'synthetic-raw-1.0'];
    }
}
