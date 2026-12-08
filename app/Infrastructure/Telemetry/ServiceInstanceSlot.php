<?php

declare(strict_types=1);

namespace App\Infrastructure\Telemetry;

/**
 * Gives each PHP process of a container an OpenTelemetry `service.instance.id` of its own: the container's instance
 * (an explicit `service.instance.id` in OTEL_RESOURCE_ATTRIBUTES, else the host name) and the lowest slot that no other
 * process holds, e.g. `3f2a9c1b0e4d-0`.
 *
 * Metrics leave with delta temporality, and the collector adds up the points of one stream and drops a point that is
 * not later than the stream's last one. php-fpm workers and artisan processes that share one instance write one stream,
 * and two exports a few milliseconds apart arrive swapped. A slot is an exclusive flock() taken at Composer's autoload,
 * before the SDK builds its resource and meter provider, and held until the request or the process ends, after the
 * SDK's export at shutdown. The points of one stream are therefore sequential. Slots are reused, so the number of
 * streams follows the container's peak concurrency, not its process ids. README, "OpenTelemetry".
 */
final class ServiceInstanceSlot
{
    /** The resource attributes without the slot, for the processes this one starts (the scheduler's commands). */
    public const string INHERITED_ATTRIBUTES = 'OTEL_RESOURCE_ATTRIBUTES_WITHOUT_SLOT';

    /** The slot of this process (php-fpm: of this request), held until it ends. */
    private static ?self $held = null; // @phpstan-ignore property.onlyWritten (holding it is the point)

    /** @param resource $lock */
    private function __construct(
        public readonly int $number,
        private readonly mixed $lock, // @phpstan-ignore property.onlyWritten (the slot is held while the file is open)
    ) {}

    /** Claims a slot and adds it to OTEL_RESOURCE_ATTRIBUTES when the OpenTelemetry SDK autoloads (bootstrap/telemetry.php). */
    public static function boot(): void
    {
        // The SDK reads these switches at autoload from the process environment too; .env is not loaded yet.
        if ( ! self::flag('OTEL_PHP_AUTOLOAD_ENABLED') || self::flag('OTEL_SDK_DISABLED')) {
            return;
        }

        error_clear_last();
        $slot = self::claim(sys_get_temp_dir());
        if ($slot === null) {
            // The process shares the container's instance, as it would without slots, so its delta points can collide again.
            error_log(sprintf(
                'OpenTelemetry: no instance slot in %s (%s); this process exports under the instance of the container,'
                . ' which other processes can share, and the collector drops delta points that arrive out of order.',
                sys_get_temp_dir(),
                error_get_last()['message'] ?? 'flock() failed',
            ));

            return;
        }

        self::$held = $slot;
        $inherited = self::env(self::INHERITED_ATTRIBUTES) ?? self::env('OTEL_RESOURCE_ATTRIBUTES') ?? '';
        self::export(self::INHERITED_ATTRIBUTES, $inherited);
        self::export('OTEL_RESOURCE_ATTRIBUTES', self::resourceAttributes($inherited, (string) gethostname(), $slot->number));
    }

    /**
     * The lowest slot in $directory that no open file holds. Null when a lock file cannot be opened or flock() fails
     * for another reason than a holder.
     */
    public static function claim(string $directory): ?self
    {
        for ($number = 0; ; $number++) {
            $path = $directory . '/otel-instance-slot-' . $number . '.lock';
            // `e` (close-on-exec): a command this process starts must not inherit the slot. `r`: a file another user created.
            $lock = @fopen($path, 'ce') ?: @fopen($path, 're');
            if ($lock === false) {
                return null;
            }

            if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return new self($number, $lock);
            }

            fclose($lock);
            if ($wouldBlock !== 1) {
                return null;
            }
        }
    }

    /** $inherited with `service.instance.id` set to the container's instance and the slot; the SDK takes the last value of a key. */
    public static function resourceAttributes(string $inherited, string $hostname, int $slot): string
    {
        $instance = $hostname;
        foreach (explode(',', $inherited) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) === 2 && trim($parts[0]) === 'service.instance.id') {
                $instance = trim($parts[1]);
            }
        }

        $attribute = 'service.instance.id=' . $instance . '-' . $slot;

        return trim($inherited) === '' ? $attribute : $inherited . ',' . $attribute;
    }

    /** Only `true` (any case) is true, as in the SDK. */
    private static function flag(string $name): bool
    {
        return strtolower(self::env($name) ?? '') === 'true';
    }

    /** The process environment first, then $_SERVER, as the SDK reads it. */
    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if ($value !== false) {
            return $value;
        }

        $server = $_SERVER[$name] ?? null;

        return is_string($server) ? $server : null;
    }

    /**
     * Sets a variable for this process and the processes it starts. Symfony Process (the scheduler's commands) passes a
     * child only the variables of the process environment that are in $_SERVER, besides $_ENV.
     */
    private static function export(string $name, string $value): void
    {
        putenv($name . '=' . $value);
        $_SERVER[$name] = $value;
    }
}
