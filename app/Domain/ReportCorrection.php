<?php

namespace App\Domain;

use InvalidArgumentException;

final class ReportCorrection
{
    /** @param array<string, mixed> $data
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $attribution
     * @return array<string, mixed>
     */
    public static function apply(array $data, array $changes, array $attribution): array
    {
        ReportData::validate($data);
        $priorHash = hash('sha256', CanonicalJson::encode($data));
        $allowed = ['sticker_model', 'sticker_hashrate_ths', 'owner', 'visual_condition'];
        if ($changes === [] || array_diff(array_keys($changes), $allowed) || array_diff(array_keys($attribution), ['report_id', 'issued_at', 'actor', 'reason', 'source']) || array_diff(['report_id', 'issued_at', 'actor', 'reason', 'source'], array_keys($attribution)) || ! is_string($attribution['reason']) || trim($attribution['reason']) === '' || mb_strlen($attribution['reason']) > 1000) {
            throw new InvalidArgumentException('Correct only physical facts and record a reason.');
        }
        $facts = array_map(fn ($field) => $field['value'], $data['physical_facts']);
        ChassisFactsData::validate(array_replace($facts, $changes));
        $changed = [];
        foreach ($changes as $field => $value) {
            $next = ReportData::field($value);
            if (CanonicalJson::encode($next) !== CanonicalJson::encode($data['physical_facts'][$field])) {
                $data['physical_facts'][$field] = $next;
                $changed[] = $field;
            }
        }
        if ($changed === []) {
            throw new InvalidArgumentException('The correction does not change a physical fact.');
        }
        sort($changed, SORT_STRING);
        $data['supersedes_id'] = $data['report_id'];
        $data['report_id'] = $attribution['report_id'];
        $data['version']++;
        $data['issued_at'] = $attribution['issued_at'];
        $data['change'] = ['kind' => 'correction', 'actor' => $attribution['actor'], 'reason' => trim($attribution['reason']), 'at' => $attribution['issued_at'], 'fields' => $changed];
        $data['physical_source'] = ReportData::field(['prior_report' => ['ref' => 'report-versions/'.$data['supersedes_id'], 'sha256' => $priorHash], 'correction' => $data['change'], 'source' => $attribution['source']]);
        $data['evidence'][] = $attribution['source'];
        ReportData::validate($data);

        return $data;
    }
}
