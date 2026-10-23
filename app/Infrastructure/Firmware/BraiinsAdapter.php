<?php

namespace App\Infrastructure\Firmware;

final class BraiinsAdapter extends VendorAdapter
{
    public const VERSION = 'synthetic-braiins-adapter-1.0';

    protected const VENDOR = 'braiins';

    protected const OPERATION = 'restore_stock';
}
