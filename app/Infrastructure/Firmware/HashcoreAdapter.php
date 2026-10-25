<?php

namespace App\Infrastructure\Firmware;

final class HashcoreAdapter extends VendorAdapter
{
    public const VERSION = 'synthetic-hashcore-adapter-1.0';

    protected const VENDOR = 'hashcore';

    protected const OPERATION = 'install_destination';
}
