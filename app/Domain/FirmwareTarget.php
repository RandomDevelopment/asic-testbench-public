<?php

namespace App\Domain;

enum FirmwareTarget: string
{
    case MegaMiner = 'megaminer';
    case Braiins = 'braiins';
    case LuxOS = 'luxos';
    case Stock = 'stock';
    case Leave = 'leave';

    public const self DEFAULT = self::MegaMiner;

    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            self::MegaMiner->value => 'MegaMiner VNish',
            self::Braiins->value => 'Braiins OS',
            self::LuxOS->value => 'LuxOS',
            self::Stock->value => 'Stock Bitmain',
            self::Leave->value => 'Leave as installed',
        ];
    }
}
