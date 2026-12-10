<?php

namespace Laravel\Envoy\Tests;

use Laravel\Envoy\Console\RunCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

class RunCommandOutputTest extends TestCase
{
    public static array $calls = [];

    private string $envoyFile;

    protected function setUp(): void
    {
        static::$calls = [];

        $this->envoyFile = tempnam(sys_get_temp_dir(), 'envoy').'.blade.php';

        file_put_contents($this->envoyFile, <<<'EOL'
@version('acme/template 1.2.3')

@servers(['local' => '127.0.0.1'])

@task('greet', ['on' => 'local'])
    echo "hello"
    echo "    indented"
    {{ $fail ?? false ? 'exit 3' : '' }}
@endtask

@success
    \Laravel\Envoy\Tests\RunCommandOutputTest::$calls[] = ['success', $task];
@endsuccess

@error
    \Laravel\Envoy\Tests\RunCommandOutputTest::$calls[] = ['error', $task];
@enderror

@finished
    \Laravel\Envoy\Tests\RunCommandOutputTest::$calls[] = ['finished', $task, $exitCode];
@endfinished
EOL);
    }

    protected function tearDown(): void
    {
        @unlink($this->envoyFile);
    }

    public function test_it_runs_a_task_and_wraps_its_output(): void
    {
        [$exitCode, $output] = $this->runEnvoy(['greet']);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('PHP '.PHP_VERSION.', Exolnet Envoy 1.0.0, Template acme/template 1.2.3', $output);
        $this->assertMatchesRegularExpression('/^TASK \[greet\] \*+$/m', $output);
        $this->assertStringContainsString('[127.0.0.1]: hello'.PHP_EOL, $output);
        $this->assertStringContainsString('[127.0.0.1]:     indented'.PHP_EOL, $output);
        $this->assertMatchesRegularExpression('/^FINISHED \*+$/m', $output);
        $this->assertSame([['success', 'greet'], ['finished', 'greet', 0]], static::$calls);
    }

    public function test_finished_callbacks_receive_the_task_and_exit_code_on_failure(): void
    {
        [$exitCode] = $this->runEnvoy(['greet', '--fail']);

        $this->assertSame(3, $exitCode);
        $this->assertSame([['error', 'greet'], ['finished', 'greet', 3]], static::$calls);
    }

    private function runEnvoy(array $arguments): array
    {
        $_SERVER['argv'] = array_merge(['envoy', 'run'], $arguments, ['--path='.$this->envoyFile]);

        $command = new RunCommand;
        $command->setApplication(new Application('Exolnet Envoy', '1.0.0'));

        $output = new BufferedOutput;
        $exitCode = $command->run(new ArgvInput($_SERVER['argv']), $output);

        return [$exitCode, $output->fetch()];
    }
}
