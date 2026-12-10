<?php

namespace Laravel\Envoy;

use Closure;
use Symfony\Component\Process\Process;

/**
 * @method string|null getConfiguredServer()
 */
abstract class RemoteProcessor
{
    /**
     * Run the given task over SSH.
     *
     * @param  \Laravel\Envoy\Task  $task
     * @param  \Closure|null  $callback
     * @return int
     */
    abstract public function run(Task $task, ?Closure $callback = null);

    /**
     * Run the given script on the given host.
     *
     * @param  string  $host
     * @param  \Laravel\Envoy\Task  $task
     * @return array
     */
    protected function getProcess($host, Task $task)
    {
        $target = $this->getConfiguredServer($host) ?: $host;

        $env = $this->getEnvironment($host);

        foreach ($env as $k => $v) {
            if ($v !== false) {
                $env[$k] = 'export '.$k.'="'.$v.'"'.PHP_EOL;
            }
        }

        if ($this->isTargetLocal($target)) {
            $executor = 'bash -se';
        } else {
            $executor = "ssh $target 'bash -se'";
        }

        $delimiter = 'EOF-LARAVEL-ENVOY';

        // Here we'll run the SSH task on the server inline. We do not need to write the
        // script out to a file or anything. We will start the SSH process then pass
        // these lines of output back to the parent callback for display purposes.
        if ($this->isRunningOnWindows() && ! $this->isTargetLocal($target)) {
            $process = Process::fromShellCommandline("ssh $target -T");

            $process->setInput(
                implode(PHP_EOL, $env)
                .'set -e '.PHP_EOL
                .str_replace("\r", '', $task->script)
            );
        } else {
            $process = Process::fromShellCommandline(
                "$executor << \\$delimiter".PHP_EOL
                .implode(PHP_EOL, $env).PHP_EOL
                .'set -e'.PHP_EOL
                .$task->script.PHP_EOL
                .$delimiter
            );
        }

        return [$target, $process->setTimeout(null)];
    }

    /**
     * Get the appropriate environment variables.
     *
     * @param  string  $host
     * @return array
     */
    protected function getEnvironment($host)
    {
        return [
            'ENVOY_HOST' => $host,
        ];
    }

    /**
     * Gather the cumulative exit code for the processes.
     *
     * @param  array  $processes
     * @return int
     */
    protected function gatherExitCodes(array $processes)
    {
        $code = 0;

        foreach ($processes as $process) {
            $code = $code + $process->getExitCode();
        }

        return $code;
    }

    /**
     * @param string $target
     * @return bool
     */
    protected function isTargetLocal(string $target): bool
    {
        return in_array($target, ['local', 'localhost', '127.0.0.1']);
    }

    /**
     * @return bool
     */
    protected function isRunningOnWindows(): bool
    {
        return strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    }
}
