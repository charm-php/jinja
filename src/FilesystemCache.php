<?php
namespace Charm\Jinja;

/**
 * @internal Parsed templates as PHP files (`<?php return [...];`) in a directory, so that opcache keeps them.
 * Written atomically (a temporary file in the same directory, then rename), with the permissions the umask gives; concurrent writers
 * of the same key write identical files, so whichever rename comes last wins. A directory that cannot be written is not an error:
 * status() says what happened and the Environment keeps its templates in memory.
 */
final class FilesystemCache
{
    private ?string $failure = null;

    public function __construct(private readonly string $dir) {}

    /**
     * The default directory: $CHARM_JINJA_CACHE (0 disables the cache: null), else $XDG_CACHE_HOME/charm/jinja, else ~/.cache/charm/jinja,
     * else sys_get_temp_dir()/charm-jinja-<uid>; the first of them that can be written. Null if there is none.
     * @return ?string the directory, or null for no filesystem cache
     */
    public static function defaultDirectory(): ?string
    {
        $env = getenv('CHARM_JINJA_CACHE');
        if ($env === '0') return null;
        $xdg = getenv('XDG_CACHE_HOME');
        $home = getenv('HOME');
        $candidates = array_filter([
            $env !== false && $env !== '' ? $env : null,
            $xdg !== false && $xdg !== '' ? "$xdg/charm/jinja" : ($home !== false && $home !== '' ? "$home/.cache/charm/jinja" : null),
            sys_get_temp_dir() . '/charm-jinja-' . (function_exists('posix_getuid') ? posix_getuid() : get_current_user()),
        ]);
        foreach ($candidates as $dir) {
            if ((is_dir($dir) || @mkdir($dir, 0777, true) || is_dir($dir)) && is_writable($dir)) return $dir;
        }
        return null;
    }

    /** "filesystem: <dir>", or "memory: <why>" once writing has failed */
    public function status(): string
    {
        return $this->failure === null ? "filesystem: {$this->dir}" : "memory: {$this->failure}";
    }

    /** the PHP source of a stored tree */
    public static function source(array $tree): string
    {
        return '<?php return ' . var_export($tree, true) . ';';
    }

    public function load(string $key): ?array
    {
        $file = "{$this->dir}/$key.php";
        if (!is_file($file)) return null;
        $tree = @include $file;
        return is_array($tree) ? $tree : null;
    }

    public function store(string $key, array $tree): void
    {
        if ($this->failure !== null) return;
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) { $this->failure = "cannot create {$this->dir}"; return; }
        $tmp = "{$this->dir}/$key.php." . bin2hex(random_bytes(6)) . '.tmp';
        $h = @fopen($tmp, 'xb');   // (mode 0666 minus the umask)
        if ($h === false) { $this->failure = "cannot write in {$this->dir}"; return; }
        $ok = fwrite($h, self::source($tree)) !== false;
        $ok = fclose($h) && $ok && @rename($tmp, "{$this->dir}/$key.php");
        if (!$ok) { @unlink($tmp); $this->failure = "cannot write in {$this->dir}"; }
    }
}
