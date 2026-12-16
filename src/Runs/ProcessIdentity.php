<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

/**
 * Who this process is, as a run's owner records it (G-391.5): the host name,
 * the PID, and an opaque PROCESS-START identity, so a PID the OS has since
 * given to another process is never mistaken for the owner.
 *
 * The start identity is `linux:<boot_id>:<pid namespace>:<start ticks>` on
 * Linux, read from /proc; null anywhere it cannot be read. A null start
 * identity makes the same-host check answer `unknown`, so such a run is never
 * reaped on a process check alone (a host supervisor or the host registry can
 * still give a positive death signal).
 */
final readonly class ProcessIdentity
{
    public function __construct(
        public string $host,
        public int $pid,
        public ?string $processStartedAt,
    ) {}

    public static function current(): self
    {
        $pid = getmypid();
        $pid = is_int($pid) ? $pid : 0;

        return new self(self::hostName(), $pid, self::startIdentity($pid));
    }

    public static function hostName(): string
    {
        $host = gethostname();

        return is_string($host) && $host !== '' ? $host : 'unknown-host';
    }

    /** The start identity of process $pid as THIS process can see it; null when it cannot be read. */
    public static function startIdentity(int $pid): ?string
    {
        if (PHP_OS_FAMILY !== 'Linux' || $pid <= 0) {
            return null;
        }
        $boot = self::read('/proc/sys/kernel/random/boot_id');
        $namespace = @readlink('/proc/self/ns/pid');
        $ticks = self::startTicks($pid);
        if ($boot === null || preg_match('/\A[0-9a-f-]{36}\z/D', strtolower($boot)) !== 1
            || ! is_string($namespace) || preg_match('/\Apid:\[[0-9]+\]\z/D', $namespace) !== 1 || $ticks === null) {
            return null;
        }

        return 'linux:'.strtolower($boot).':'.$namespace.':'.$ticks;
    }

    /** Field 22 of /proc/<pid>/stat (start time in clock ticks since boot); null when the process is not visible. */
    public static function startTicks(int $pid): ?string
    {
        $stat = self::read('/proc/'.$pid.'/stat');
        if ($stat === null) {
            return null;
        }
        // The command name (field 2) may hold spaces and parentheses: the
        // fields that follow start after its LAST closing parenthesis.
        $close = strrpos($stat, ')');
        if ($close === false) {
            return null;
        }
        $fields = preg_split('/ +/', trim(substr($stat, $close + 1)));
        $ticks = is_array($fields) ? ($fields[19] ?? null) : null;

        return is_string($ticks) && preg_match('/\A[0-9]{1,20}\z/D', $ticks) === 1 ? $ticks : null;
    }

    /** Whether this process's /proc hides other users' processes (G-391.5); true when that cannot be read. */
    public static function pidsHidden(): bool
    {
        $mounts = @file_get_contents('/proc/self/mountinfo');

        return self::hidesPids(is_string($mounts) ? $mounts : '');
    }

    /**
     * Whether a /proc/self/mountinfo text mounts /proc with `hidepid` set to
     * anything but `0` or `off`. The LAST proc mount on exactly `/proc` is
     * the one a read sees. No such mount, or an unreadable text, reads as
     * hidden: what cannot be confirmed visible never yields a death signal.
     */
    public static function hidesPids(string $mountinfo): bool
    {
        $options = null;
        foreach (explode("\n", $mountinfo) as $line) {
            $split = strpos($line, ' - ');
            if ($split === false) {
                continue;
            }
            $before = explode(' ', substr($line, 0, $split));
            $after = explode(' ', substr($line, $split + 3));
            if (($before[4] ?? null) === '/proc' && $after[0] === 'proc' && isset($after[2])) {
                $options = $after[2];
            }
        }
        if ($options === null) {
            return true;
        }
        foreach (explode(',', $options) as $option) {
            if (str_starts_with($option, 'hidepid=') && ! in_array(substr($option, 8), ['0', 'off'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function read(string $path): ?string
    {
        $content = @file_get_contents($path);

        return is_string($content) ? trim($content) : null;
    }
}
