<?php

namespace Laravel\Envoy\Console;

use Illuminate\Support\Str;
use Laravel\Envoy\Compiler;
use Laravel\Envoy\ParallelSSH;
use Laravel\Envoy\SSH;
use Laravel\Envoy\Task;
use Laravel\Envoy\TaskContainer;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Process\Process;

class RunCommand extends SymfonyCommand
{
    use Command;

    /**
     * Command line options that should not be gathered dynamically.
     *
     * @var array
     */
    protected $ignoreOptions = [
        '--continue',
        '--pretend',
        '--help',
        '--quiet',
        '--version',
        '--ansi',
        '--no-ansi',
        '--no-interaction',
        '--verbose',
    ];

    /**
     * The hosts that have already been assigned a color for output.
     *
     * @var array
     */
    protected $hostsWithColor = [];

    /**
     * Configure the command options.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this->setName('run')
                ->setDescription('Run an Envoy task.')
                ->addArgument('task', InputArgument::REQUIRED)
                ->addOption('continue', null, InputOption::VALUE_NONE, 'Continue running even if a task fails')
                ->addOption('pretend', null, InputOption::VALUE_NONE, 'Dump Bash script for inspection')
                ->addOption('path', null, InputOption::VALUE_REQUIRED, 'The path to the Envoy.blade.php file')
                ->addOption('conf', null, InputOption::VALUE_REQUIRED, 'The name of the Envoy file', 'Envoy.blade.php');

        foreach ($_SERVER['argv'] as $argument) {
            if (! Str::startsWith($argument, '--') || in_array($argument, $this->ignoreOptions)) {
                continue;
            }

            $option = explode('=', substr($argument, 2), 2);

            if (! $this->getDefinition()->hasOption($option[0])) {
                $this->addOption(
                    $option[0],
                    null,
                    count($option) === 1 ? InputOption::VALUE_NONE : InputOption::VALUE_REQUIRED
                );
            }
        }
    }

    /**
     * Execute the command.
     *
     * @return int
     */
    protected function fire()
    {
        $container = $this->loadTaskContainer();

        $this->displayVersions($container);

        $exitCode = 0;

        foreach ($this->getTasks($container) as $task) {
            $thisCode = (int) $this->runTask($container, $task);

            if (0 !== $thisCode) {
                $exitCode = $thisCode;
            }

            if ($thisCode > 0 && ! $this->input->getOption('continue')) {
                $this->output->writeln('[<fg=red>✗</>] <fg=red>This task did not complete successfully on one of your servers.</>');

                break;
            }
        }

        if (! $thisCode) {
            foreach ($container->getSuccessCallbacks() as $callback) {
                call_user_func($callback, $this->argument('task'));
            }
        }

        if ($finishedCallbacks = $container->getFinishedCallbacks()) {
            $this->output->writeln('');
            $this->output->writeln('FINISHED '.str_repeat('*', $this->terminal->getWidth() - 9));
        }

        foreach ($finishedCallbacks as $callback) {
            call_user_func($callback, $this->argument('task'), $exitCode);
        }

        if ((int) $exitCode === 0) {
            $this->output->writeln('');
        }

        return $exitCode;
    }

    /**
     * Get the tasks from the container based on user input.
     *
     * @param  \Laravel\Envoy\TaskContainer  $container
     * @return array
     */
    protected function getTasks($container)
    {
        return $this->buildTaskList($container, $this->argument('task'));
    }

    /**
     * Build a list of tasks starting from a task or macro name.
     *
     * @param  array  $tasks
     * @param  \Laravel\Envoy\TaskContainer  $container
     * @param  string  $task
     * @return array
     */
    protected function buildTaskList($container, $task, $tasks = []): array
    {
        if ($macro = $container->getMacro($task)) {
            foreach ($macro as $task) {
                $tasks = $this->buildTaskList($container, $task, $tasks);
            }

            return $tasks;
        }

        return array_merge($tasks, [$task]);
    }

    /**
     * Run the given task out of the container.
     *
     * @param  \Laravel\Envoy\TaskContainer  $container
     * @param  string  $task
     * @return null|int|void
     */
    protected function runTask($container, $task)
    {
        $macroOptions = $container->getMacroOptions($this->argument('task'));

        $confirm = $container->getTask($task, $macroOptions)->confirm;

        if ($confirm && ! $this->confirmTaskWithUser($task, $confirm)) {
            return;
        }

        $this->output->writeln('');
        $this->output->writeln('TASK ['.$task.'] '.str_repeat('*', $this->terminal->getWidth() - 8 - strlen($task)));

        foreach ($container->getBeforeCallbacks() as $callback) {
            call_user_func($callback, $task);
        }

        if (($exitCode = $this->runTaskOverSSH($container->getTask($task, $macroOptions))) > 0) {
            foreach ($container->getErrorCallbacks() as $callback) {
                call_user_func($callback, $task);
            }

            return $exitCode;
        }

        foreach ($container->getAfterCallbacks() as $callback) {
            call_user_func($callback, $task);
        }
    }

    /**
     * Run the given task and return the exit code.
     *
     * @param  \Laravel\Envoy\Task  $task
     * @return int
     */
    protected function runTaskOverSSH(Task $task)
    {
        // If the pretending option has been set, we'll simply dump the script out to the command
        // line so the developer can inspect it which is useful for just inspecting the script
        // before it is actually run against these servers. Allows checking for errors, etc.
        if ($this->pretending()) {
            echo $task->script.PHP_EOL;

            return 1;
        } else {
            return $this->passToRemoteProcessor($task);
        }
    }

    /**
     * Run the given task and return the exit code.
     *
     * @param  \Laravel\Envoy\Task  $task
     * @return int
     */
    protected function passToRemoteProcessor(Task $task)
    {
        return $this->getRemoteProcessor($task)->run($task, function ($type, $host, $line) {
            if (Str::startsWith($line, 'Warning: Permanently added ')) {
                return;
            }

            $this->displayOutput($type, $host, $line);
        });
    }

    /**
     * Display the given output line.
     *
     * @param  string  $type
     * @param  string  $host
     * @param  string  $line
     * @return void
     */
    protected function displayOutput($type, $host, $line)
    {
        $pattern = '/[a-z_][a-z0-9_-]*@(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]/';

        // Hide the SSH options from the host prefix, keeping only "user@hostname" when possible.
        if (preg_match($pattern, $host, $matches)) {
            $host = $matches[0];
        }

        $hostColor = $this->getHostColor($host);

        foreach (explode("\n", $line) as $line) {
            // Only right trim the line to keep its indentation.
            $line = rtrim($line);

            if ($line === '') {
                continue;
            }

            if ($type === Process::ERR) {
                $line = '<fg=red>'.$line.'</>';
            }

            $this->output->write($hostColor.': '.$line.PHP_EOL);
        }
    }

    /**
     * Load the task container instance with the Envoy file.
     *
     * @return \Laravel\Envoy\TaskContainer
     */
    protected function loadTaskContainer()
    {
        $path = $this->input->getOption('path', '');

        $file = $this->input->getOption('conf');
        $envoyFile = $path;

        if (! file_exists($envoyFile ?? '')
            && ! file_exists($envoyFile = getcwd().'/'.$file)
            && ! file_exists($envoyFile .= '.blade.php')
        ) {
            echo "{$file} not found.".PHP_EOL;

            exit(1);
        }

        with($container = new TaskContainer)->load(
            $envoyFile,
            new Compiler,
            array_merge($this->getOptions(), ['__task' => $this->argument('task')])
        );

        return $container;
    }

    /**
     * Return the hostname wrapped in a color tag.
     *
     * @param  string  $host
     * @return string
     */
    protected function getHostColor($host)
    {
        $colors = ['yellow', 'cyan', 'magenta', 'blue'];

        if (! in_array($host, $this->hostsWithColor)) {
            $this->hostsWithColor[] = $host;
        }

        $color = $colors[array_search($host, $this->hostsWithColor) % count($colors)];

        return "<fg={$color}>[{$host}]</>";
    }

    /**
     * Determine if the SSH command should be dumped.
     *
     * @return bool
     */
    protected function pretending()
    {
        return $this->input->getOption('pretend');
    }

    /**
     * Get the SSH processor for the task.
     *
     * @param  \Laravel\Envoy\Task  $task
     * @return \Laravel\Envoy\RemoteProcessor
     */
    protected function getRemoteProcessor(Task $task)
    {
        return $task->parallel ? new ParallelSSH : new SSH;
    }
}
