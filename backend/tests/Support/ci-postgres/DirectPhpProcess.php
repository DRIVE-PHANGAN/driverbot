<?php

declare(strict_types=1);
use Symfony\Component\Process\Process;

/** QA-only direct PHP child; preserves the original race's Symfony Process API. */
final class C06DirectPhpProcess extends Process
{
    private mixed $nativeHandle = null;

    private ?int $nativePid = null;

    private ?int $nativeExit = null;

    private bool $terminatedByHarness = false;

    private float $startedAt = 0;

    private ?string $directory = null;

    public function __construct(private array $fixedCommand, private string $fixedCwd, private array $fixedEnvironment,
        private string $jsonInput, private float $boundedTimeout = 20)
    {
        parent::__construct($fixedCommand, $fixedCwd, $fixedEnvironment, $jsonInput, $boundedTimeout);
        C06PgGuard::assertEnvironment();
        $allowedOperations = [C06PgGuard::SOURCE.'/tests/Support/pricing_global_calendar_worker.php' => ['quote_reader', 'calendar_writer', 'activation_writer'], C06PgGuard::SOURCE.'/tests/Support/booking_interval_worker.php' => ['extension_writer', 'price_override_writer', 'approve_writer', 'restore_writer']];
        $allowedWorker = array_keys($allowedOperations);
        if (getenv('C06_PG_ROLE_KIND') !== 'parent' || count($fixedCommand) !== 2
            || ! C06PgGuard::same($fixedCommand[0], PHP_BINARY) || ! in_array($fixedCommand[1], $allowedWorker, true)
            || ! C06PgGuard::same($fixedCwd, C06PgGuard::SOURCE) || $boundedTimeout !== 20.0 || strlen($jsonInput) > 65_536) {
            throw new RuntimeException('Unreviewed snapshot worker command/cwd/input bound.');
        }
        $input = json_decode($jsonInput, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($input) || ! in_array($input['operation'] ?? null, $allowedOperations[$fixedCommand[1]], true)) {
            throw new RuntimeException('Unknown snapshot worker operation.');
        }
        foreach ($fixedEnvironment as $key => $value) {
            if (! in_array($key, ['APP_ENV', 'APP_KEY', 'DB_CONNECTION', 'DB_URL', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER',
                'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_SEARCH_PATH', 'DB_SSLMODE'], true)
                || (string) getenv($key) !== (string) $value) {
                throw new RuntimeException('Snapshot worker environment override: '.$key);
            }
        }
    }

    public function start(?callable $callback = null, array $env = []): void
    {
        if ($callback !== null || $env !== [] || $this->directory !== null) {
            throw new RuntimeException('Snapshot workers are single-start and have a fixed environment.');
        }
        C06PgGuard::assertDatabase();
        $this->directory = C06PgGuard::run().'/processes/'.bin2hex(random_bytes(12));
        if (! mkdir($this->directory, 0700) || ! C06PgGuard::same((string) realpath($this->directory), $this->directory)) {
            throw new RuntimeException('Snapshot worker directory allocation failed.');
        }
        $environment = getenv();
        $environment['C06_PG_ROLE_KIND'] = 'worker';
        $environment['C06_PG_PROCESS_DIRECTORY'] = $this->directory;
        // Keep installed extensions; deny process execution inside the fixed child.
        $command = [$this->fixedCommand[0], '-d', 'disable_functions=proc_open,popen,exec,shell_exec,system,passthru', $this->fixedCommand[1]];
        // Worker bootstrap replaces these before creating its fresh application.
        foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE', 'APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE', 'APP_EVENTS_CACHE', 'LARAVEL_STORAGE_PATH'] as $key) {
            unset($environment[$key]);
        }
        $pipes = [];
        $this->nativeHandle = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $this->directory.'/stdout.log', 'w'],
            2 => ['file', $this->directory.'/stderr.log', 'w']], $pipes, $this->fixedCwd, $environment, ['bypass_shell' => true]);
        if (! is_resource($this->nativeHandle)) {
            throw new RuntimeException('Direct snapshot PHP worker launch failed.');
        }
        $status = proc_get_status($this->nativeHandle);
        $this->nativePid = (int) $status['pid'];
        $this->startedAt = microtime(true);
        file_put_contents($this->directory.'/launch.json', json_encode(['pid' => $this->nativePid, 'parent_pid' => getmypid(),
            'command' => $this->fixedCommand, 'started_at' => $this->startedAt, 'cwd' => $this->fixedCwd,
            'operation' => json_decode($this->jsonInput, true, 32, JSON_THROW_ON_ERROR)['operation'], 'bypass_shell' => true], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        if (fwrite($pipes[0], $this->jsonInput) !== strlen($this->jsonInput)) {
            fclose($pipes[0]);
            $this->stop(0);
            throw new RuntimeException('Snapshot worker stdin write was incomplete.');
        }
        fclose($pipes[0]);
    }

    private function poll(): bool
    {
        if (! is_resource($this->nativeHandle)) {
            return false;
        }
        $status = proc_get_status($this->nativeHandle);
        if ((int) $status['pid'] !== $this->nativePid) {
            throw new RuntimeException('Snapshot owned process handle identity mismatch.');
        }
        if (! $status['running']) {
            $exit = (int) $status['exitcode'];
            $closed = proc_close($this->nativeHandle);
            $this->nativeHandle = null;
            $this->nativeExit = $exit >= 0 ? $exit : ($closed >= 0 ? $closed : null);
            if ($this->nativeExit === null) {
                throw new RuntimeException('Snapshot native exit code is unavailable.');
            }
            file_put_contents($this->directory.'/completion.json', json_encode(['pid' => $this->nativePid, 'exit_code' => $this->nativeExit,
                'terminated_by_harness' => $this->terminatedByHarness], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return false;
        }

        return true;
    }

    public function isRunning(): bool
    {
        $running = $this->poll();
        if ($running && microtime(true) - $this->startedAt > $this->boundedTimeout) {
            $this->stop(0);
            throw new RuntimeException('Snapshot owned worker exceeded its20second timeout.');
        }
        if ($running) {
            foreach (['stdout.log', 'stderr.log'] as $name) {
                clearstatcache(true, $this->directory.'/'.$name);
                if (filesize($this->directory.'/'.$name) > 131_072) {
                    $this->stop(0);
                    throw new RuntimeException('Snapshot worker output exceeded128KiB.');
                }
            }
        }

        return $running;
    }

    public function wait(?callable $callback = null): int
    {
        if ($callback !== null || $this->directory === null) {
            throw new RuntimeException('Snapshot wait requires one started fixed worker.');
        }
        while ($this->isRunning()) {
            usleep(20_000);
        }

        return $this->nativeExit ?? throw new RuntimeException('Snapshot worker has no observed exit code.');
    }

    public function isSuccessful(): bool
    {
        return ! $this->isRunning() && $this->nativeExit === 0 && ! $this->terminatedByHarness;
    }

    public function getOutput(): string
    {
        return $this->output('stdout.log');
    }

    public function getErrorOutput(): string
    {
        return $this->output('stderr.log');
    }

    private function output(string $name): string
    {
        if ($this->directory === null) {
            return '';
        }
        $output = file_get_contents($this->directory.'/'.$name, false, null, 0, 131_073);
        if (! is_string($output) || strlen($output) > 131_072) {
            throw new RuntimeException('Snapshot output read failed its bound.');
        }

        return $output;
    }

    public function getPid(): ?int
    {
        return $this->nativePid;
    }

    public function stop(float $timeout = 10, ?int $signal = null): ?int
    {
        if ($this->poll()) {
            $this->terminatedByHarness = true;
            if (! proc_terminate($this->nativeHandle, $signal ?? 15)) {
                throw new RuntimeException('Cannot terminate the retained snapshot worker handle.');
            }
            $deadline = microtime(true) + 3;
            while ($this->poll() && microtime(true) < $deadline) {
                usleep(20_000);
            }
            if (is_resource($this->nativeHandle)) {
                throw new RuntimeException('Retained snapshot worker did not stop.');
            }
        }

        return $this->nativeExit;
    }
}
