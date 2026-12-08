<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Telemetry;

use App\Infrastructure\Telemetry\ServiceInstanceSlot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ServiceInstanceSlotTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/otel-slot-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{string, string}> */
    public static function attributes(): iterable
    {
        yield 'no attributes: the host name' => ['', 'service.instance.id=3f2a9c1b0e4d-2'];
        yield 'other attributes are kept' => [
            'deployment.environment.name=production',
            'deployment.environment.name=production,service.instance.id=3f2a9c1b0e4d-2',
        ];
        yield 'the last explicit instance wins, as in the SDK' => [
            'service.instance.id=a, service.instance.id = b ',
            'service.instance.id=a, service.instance.id = b ,service.instance.id=b-2',
        ];
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function children(): iterable
    {
        $child = 'require "vendor/autoload.php"; echo getenv("OTEL_RESOURCE_ATTRIBUTES");';
        yield 'a shell command' => [[], 'passthru(' . var_export(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child), true) . ');'];
        foreach (['GPCS', 'EGPCS'] as $order) {
            yield 'Symfony Process, as the scheduler starts a command, variables_order=' . $order => [
                ['-d', 'variables_order=' . $order],
                '$child = new Symfony\Component\Process\Process([PHP_BINARY, "-r", ' . var_export($child, true) . ']);'
                . ' $child->mustRun(); echo $child->getOutput();',
            ];
        }
    }

    public function test_each_holder_gets_the_lowest_free_slot_and_a_freed_slot_is_taken_again(): void
    {
        $first = ServiceInstanceSlot::claim($this->directory);
        $second = ServiceInstanceSlot::claim($this->directory);

        self::assertSame(0, $first?->number);
        self::assertSame(1, $second?->number);

        unset($first);

        self::assertSame(0, ServiceInstanceSlot::claim($this->directory)?->number);
    }

    public function test_a_killed_process_frees_its_slot(): void
    {
        $holder = $this->php(
            '$slot = App\Infrastructure\Telemetry\ServiceInstanceSlot::claim(sys_get_temp_dir()); echo "held\n"; sleep(30);',
            ['OTEL_PHP_AUTOLOAD_ENABLED' => 'false'],
        );
        $holder->start();
        $holder->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'held'));

        $whileHeld = ServiceInstanceSlot::claim($this->directory);
        self::assertSame(1, $whileHeld?->number);

        $holder->stop(0, SIGKILL);

        self::assertSame(0, ServiceInstanceSlot::claim($this->directory)?->number);
    }

    /** php-fpm and artisan: the SDK exports in a shutdown function, so the slot must still be held then. */
    public function test_the_autoloader_claims_a_slot_and_holds_it_through_the_shutdown_functions(): void
    {
        $process = $this->php(
            'register_shutdown_function(static function (): void {'
            . ' echo getenv("OTEL_RESOURCE_ATTRIBUTES"), "\n", App\Infrastructure\Telemetry\ServiceInstanceSlot::claim(sys_get_temp_dir())?->number;'
            . ' });',
        );
        $process->mustRun();

        self::assertSame(
            "deployment.environment.name=test,service.instance.id=web,service.instance.id=web-0\n1",
            $process->getOutput(),
        );
    }

    /**
     * The scheduler starts each command as a process of its own, which inherits the environment of the scheduler.
     *
     * @param  list<string>  $options
     */
    #[DataProvider('children')]
    public function test_a_process_started_by_a_process_with_a_slot_takes_its_own_slot_of_the_same_instance(array $options, string $code): void
    {
        $process = $this->php($code, [], $options);
        $process->mustRun();

        self::assertSame(
            'deployment.environment.name=test,service.instance.id=web,service.instance.id=web-1',
            $process->getOutput(),
        );
    }

    public function test_a_process_without_a_slot_keeps_the_instance_of_the_container_and_says_so(): void
    {
        $missing = $this->directory . '/missing';
        $process = $this->php('echo getenv("OTEL_RESOURCE_ATTRIBUTES");', ['TMPDIR' => $missing], ['-d', 'error_log=']);
        $process->mustRun();

        self::assertSame('deployment.environment.name=test,service.instance.id=web', $process->getOutput());
        self::assertStringContainsString('OpenTelemetry: no instance slot in ' . $missing, $process->getErrorOutput());
    }

    public function test_nothing_changes_while_the_sdk_does_not_autoload(): void
    {
        $process = $this->php('echo getenv("OTEL_RESOURCE_ATTRIBUTES");', ['OTEL_PHP_AUTOLOAD_ENABLED' => false]);
        $process->mustRun();

        self::assertSame('deployment.environment.name=test,service.instance.id=web', $process->getOutput());
        self::assertSame([], glob($this->directory . '/*'));
    }

    #[DataProvider('attributes')]
    public function test_the_slot_is_added_to_the_instance_of_the_container(string $inherited, string $expected): void
    {
        self::assertSame($expected, ServiceInstanceSlot::resourceAttributes($inherited, '3f2a9c1b0e4d', 2));
    }

    /**
     * A PHP process in the project root that loads Composer's autoloader first, as public/index.php and artisan do.
     *
     * @param  array<string, string|false>  $environment  false removes a variable
     * @param  list<string>  $options  options of the PHP binary
     */
    private function php(string $code, array $environment = [], array $options = []): Process
    {
        return new Process(
            [PHP_BINARY, ...$options, '-r', 'require "vendor/autoload.php"; ' . $code],
            dirname(__DIR__, 4),
            [
                'TMPDIR' => $this->directory,
                'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
                'OTEL_SDK_DISABLED' => false,
                'OTEL_RESOURCE_ATTRIBUTES' => 'deployment.environment.name=test,service.instance.id=web',
                ServiceInstanceSlot::INHERITED_ATTRIBUTES => false,
                ...$environment,
            ],
        );
    }
}
