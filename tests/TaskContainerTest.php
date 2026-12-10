<?php

namespace Laravel\Envoy\Tests;

use Laravel\Envoy\Compiler;
use Laravel\Envoy\TaskContainer;
use PHPUnit\Framework\TestCase;

class TaskContainerTest extends TestCase
{
    public static array $calls = [];

    private string $directory;

    private string $workingDirectory;

    protected function setUp(): void
    {
        static::$calls = [];

        $this->workingDirectory = getcwd();
        $this->directory = sys_get_temp_dir().'/envoy-tests-'.bin2hex(random_bytes(6));

        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        chdir($this->workingDirectory);

        $this->deleteDirectory($this->directory);
    }

    public function test_variables_defined_in_an_imported_file_are_available(): void
    {
        $this->write('shared.blade.php', <<<'EOL'
@setup
    $greeting = 'hello from '.$name;
@endsetup
EOL);

        $this->write('Envoy.blade.php', <<<EOL
@import('{$this->directory}/shared.blade.php')

@task('greet')
    echo "{{ \$greeting }}"
@endtask
EOL);

        $container = $this->load('Envoy.blade.php', ['name' => 'envoy']);

        $this->assertStringContainsString('echo "hello from envoy"', $container->getTask('greet')->script);
    }

    public function test_import_resolves_a_package_from_the_envoy_vendor_directory(): void
    {
        $this->write('vendor/acme/template/Envoy.blade.php', "@task('deploy')\n    echo envoy-vendor\n@endtask");

        $this->write('Envoy.blade.php', "@import('acme/template')");

        $container = $this->load('Envoy.blade.php', [], $this->directory.'/vendor');

        $this->assertStringContainsString('echo envoy-vendor', $container->getTask('deploy')->script);
    }

    public function test_import_falls_back_to_the_vendor_directory_of_the_working_directory(): void
    {
        $this->write('project/vendor/acme/template/Envoy.blade.php', "@task('deploy')\n    echo project-vendor\n@endtask");
        $this->write('project/Envoy.blade.php', "@import('acme/template')");

        chdir($this->directory.'/project');

        $container = $this->load('project/Envoy.blade.php', [], $this->directory.'/empty-vendor');

        $this->assertStringContainsString('echo project-vendor', $container->getTask('deploy')->script);
    }

    public function test_import_prefers_the_envoy_vendor_directory_over_the_working_directory(): void
    {
        $this->write('vendor/acme/template/Envoy.blade.php', "@task('deploy')\n    echo envoy-vendor\n@endtask");
        $this->write('project/vendor/acme/template/Envoy.blade.php', "@task('deploy')\n    echo project-vendor\n@endtask");
        $this->write('project/Envoy.blade.php', "@import('acme/template')");

        chdir($this->directory.'/project');

        $container = $this->load('project/Envoy.blade.php', [], $this->directory.'/vendor');

        $this->assertStringContainsString('echo envoy-vendor', $container->getTask('deploy')->script);
    }

    public function test_servers_can_be_generated_from_setup_imports_and_options(): void
    {
        $this->write('servers.blade.php', <<<'EOL'
@setup
    $hosts = ['production' => 'deploy@example.com', 'staging' => 'deploy@staging.example.com'];
@endsetup
EOL);

        $this->write('Envoy.blade.php', <<<EOL
@import('{$this->directory}/servers.blade.php')

@setup
    \$server = \$hosts[\$env];
@endsetup

@servers(['web' => \$server])
EOL);

        $container = new TaskContainer;
        $container->loadServers($this->directory.'/Envoy.blade.php', new Compiler, ['env' => 'staging']);

        $this->assertSame('deploy@staging.example.com', $container->getServer('web'));
    }

    public function test_callbacks_receive_the_task(): void
    {
        $this->write('Envoy.blade.php', <<<'EOL'
@success
    \Laravel\Envoy\Tests\TaskContainerTest::$calls[] = ['success', $task];
@endsuccess

@after
    \Laravel\Envoy\Tests\TaskContainerTest::$calls[] = ['after', $task];
@endafter

@error
    \Laravel\Envoy\Tests\TaskContainerTest::$calls[] = ['error', $task];
@enderror

@finished
    \Laravel\Envoy\Tests\TaskContainerTest::$calls[] = ['finished', $task, $exitCode];
@endfinished
EOL);

        $container = $this->load('Envoy.blade.php', ['task' => 'value from the Envoy file']);

        foreach ($container->getAfterCallbacks() as $callback) {
            $callback('deploy:build');
        }

        foreach ($container->getErrorCallbacks() as $callback) {
            $callback('deploy:check');
        }

        foreach ($container->getSuccessCallbacks() as $callback) {
            $callback('deploy');
        }

        foreach ($container->getFinishedCallbacks() as $callback) {
            $callback('deploy', 1);
        }

        $this->assertSame([
            ['after', 'deploy:build'],
            ['error', 'deploy:check'],
            ['success', 'deploy'],
            ['finished', 'deploy', 1],
        ], static::$calls);
    }

    public function test_template_version_is_registered(): void
    {
        $this->write('Envoy.blade.php', "@version('acme/template 1.2.3')");

        $this->assertSame('acme/template 1.2.3', $this->load('Envoy.blade.php')->getTemplateVersion());
    }

    private function load(string $file, array $data = [], ?string $vendorPath = null): TaskContainer
    {
        $container = new TestTaskContainer($vendorPath ?? $this->directory.'/empty-vendor');
        $container->load($this->directory.'/'.$file, new Compiler, $data);

        return $container;
    }

    private function write(string $file, string $contents): void
    {
        $path = $this->directory.'/'.$file;

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }

    private function deleteDirectory(string $directory): void
    {
        foreach (array_diff(scandir($directory), ['.', '..']) as $item) {
            is_dir($path = $directory.'/'.$item) ? $this->deleteDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }
}

class TestTaskContainer extends TaskContainer
{
    public function __construct(private string $vendorPath)
    {
    }

    protected function getVendorPath()
    {
        return $this->vendorPath;
    }
}
