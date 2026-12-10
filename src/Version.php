<?php

namespace Laravel\Envoy;

use Composer\InstalledVersions;
use OutOfBoundsException;

class Version
{
    /**
     * The name of this package in Composer.
     *
     * @var string
     */
    public const PACKAGE = 'exolnet/envoy';

    /**
     * Get the installed version of Envoy, or "dev" when Composer can't tell.
     *
     * @return string
     */
    public static function installed()
    {
        if (! class_exists(InstalledVersions::class)) {
            return 'dev';
        }

        try {
            return InstalledVersions::getPrettyVersion(static::PACKAGE) ?? 'dev';
        } catch (OutOfBoundsException) {
            return 'dev';
        }
    }
}
