<?php

namespace Laravel\Envoy\Tests;

use Composer\InstalledVersions;
use Laravel\Envoy\Version;
use PHPUnit\Framework\TestCase;

class VersionTest extends TestCase
{
    public function test_installed_version_comes_from_composer(): void
    {
        $expected = InstalledVersions::getPrettyVersion(Version::PACKAGE);

        $this->assertNotNull($expected);
        $this->assertSame($expected, Version::installed());
    }

    public function test_binary_reports_the_installed_version(): void
    {
        $output = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../bin/envoy').' --version --no-ansi');

        $this->assertSame('Exolnet Envoy '.Version::installed(), trim((string) $output));
    }
}
