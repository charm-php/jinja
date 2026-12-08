<?php
namespace Charm\Jinja\Tests;

use Charm\Jinja\{DirectoryLoader, Environment, FilesystemCache, Stamped};
use PHPUnit\Framework\TestCase;

/** a loader that counts how often it is asked for a source and for a stamp */
final class CountingLoader implements Stamped
{
    public int $sources = 0;
    public int $stamps = 0;
    private DirectoryLoader $inner;
    public function __construct(string $dir) { $this->inner = new DirectoryLoader($dir); }
    public function identity(): string { return $this->inner->identity(); }
    public function stamp(string $name): ?string { $this->stamps++; return $this->inner->stamp($name); }
    public function source(string $name): ?string { $this->sources++; return $this->inner->source($name); }
}

final class CacheTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/charm-jinja-test-' . bin2hex(random_bytes(4));
        mkdir("{$this->tmp}/tpl", 0777, true);
        file_put_contents("{$this->tmp}/tpl/a.jinja", 'A{{ x }}');
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->tmp);
    }

    private function env(CountingLoader $loader, array $opts = []): Environment
    {
        return new Environment(...($opts + ['loader' => $loader, 'cache' => "{$this->tmp}/cache"]));
    }

    public function testFreshHitReadsNoSource(): void
    {
        $l1 = new CountingLoader("{$this->tmp}/tpl");
        $this->assertSame('A1', $this->env($l1)->load('a.jinja')->render(['x' => 1]));
        $this->assertSame(1, $l1->sources);

        $l2 = new CountingLoader("{$this->tmp}/tpl");   // another process, as far as the cache can tell
        $env = $this->env($l2);
        $this->assertSame('A2', $env->load('a.jinja')->render(['x' => 2]));
        $this->assertSame(0, $l2->sources, 'the source was read although the compiled template was fresh');
        $this->assertSame(1, $l2->stamps);
        $env->load('a.jinja');
        $this->assertSame(2, $l2->stamps, 'every load checks the stamp');
        $this->assertSame(0, $l2->sources);
    }

    public function testChangedMtimeOrSizeRecompiles(): void
    {
        $file = "{$this->tmp}/tpl/a.jinja";
        $l = new CountingLoader("{$this->tmp}/tpl");
        $this->assertSame('A1', $this->env($l)->load('a.jinja')->render(['x' => 1]));

        touch($file, filemtime($file) + 10);   // same size, new mtime
        $env = $this->env($l);
        $env->load('a.jinja');
        $this->assertSame(2, $l->sources);

        file_put_contents($file, 'BB{{ x }}');   // new size; the mtime is put back
        touch($file, filemtime($file) + 10);
        $this->assertSame('BB1', $this->env($l)->load('a.jinja')->render(['x' => 1]));
        $this->assertSame(3, $l->sources);

        $mtime = filemtime($file);   // an edit that keeps size and mtime is missed (documented; see strictReload)
        file_put_contents($file, 'DD{{ x }}');
        touch($file, $mtime);
        $this->assertSame('BB1', $this->env($l)->load('a.jinja')->render(['x' => 1]));
    }

    public function testStrictReloadSeesSameSizeSameMtimeEdits(): void
    {
        $file = "{$this->tmp}/tpl/a.jinja";
        $l = new CountingLoader("{$this->tmp}/tpl");
        $mtime = filemtime($file);
        $this->assertSame('A1', $this->env($l, ['strictReload' => true])->load('a.jinja')->render(['x' => 1]));
        file_put_contents($file, 'B{{ x }}');
        touch($file, $mtime);
        $this->assertSame('B1', $this->env($l, ['strictReload' => true])->load('a.jinja')->render(['x' => 1]));
    }

    public function testAutoReloadFalseNeverStats(): void
    {
        $l = new CountingLoader("{$this->tmp}/tpl");
        $env = $this->env($l, ['autoReload' => false]);
        $env->load('a.jinja');
        $env->load('a.jinja');
        $this->assertSame(0, $l->stamps);
        $this->assertSame(1, $l->sources);
        $l2 = new CountingLoader("{$this->tmp}/tpl");
        $this->env($l2, ['autoReload' => false])->load('a.jinja');
        $this->assertSame(0, $l2->stamps);
        $this->assertSame(0, $l2->sources, 'compiled by the first environment');
    }

    public function testStringsAreKeyedByContent(): void
    {
        $e1 = new Environment(cache: "{$this->tmp}/cache");
        $this->assertSame('1', $e1->fromString('{{ x }}')->render(['x' => 1]));
        $this->assertSame($e1->fromString('{{ x }}'), $e1->fromString('{{ x }}'), 'one Template per source');
        $this->assertCount(1, glob("{$this->tmp}/cache/*.php"));
        $e2 = new Environment(cache: "{$this->tmp}/cache");
        $this->assertSame('2', $e2->fromString('{{ x }}')->render(['x' => 2]));
        $this->assertCount(1, glob("{$this->tmp}/cache/*.php"));
        $e2->fromString('{{ x }}!');
        $this->assertCount(2, glob("{$this->tmp}/cache/*.php"));
        $this->assertCount(2, glob("{$this->tmp}/cache/*.php"));
        (new Environment(trimBlocks: true, cache: "{$this->tmp}/cache"))->fromString('{{ x }}');
        $this->assertCount(3, glob("{$this->tmp}/cache/*.php"), 'options are part of the key');
    }

    public function testNoPartialFilesWithConcurrentWriters(): void
    {
        $dir = "{$this->tmp}/cache";
        $src = '{% for i in range(300) %}{{ i }} {{ "x" * i }}{% endfor %}';
        $script = sprintf('require %s; $e = new Charm\Jinja\Environment(cache: %s); for ($i = 0; $i < 30; $i++) { $e = new Charm\Jinja\Environment(cache: %s); $e->fromString(%s); }',
            var_export(__DIR__ . '/../vendor/autoload.php', true), var_export($dir, true), var_export($dir, true), var_export($src, true));
        $procs = [];
        for ($i = 0; $i < 6; $i++) $procs[] = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        $cache = new FilesystemCache($dir);
        $key = sha1(Environment::VERSION . (new \ReflectionMethod(Environment::class, 'options'))->invoke(new Environment()) . "\0string\0" . $src);
        $seen = 0;
        $alive = true;
        while ($alive) {   // read while they write
            $alive = false;
            foreach ($procs as $p) if (proc_get_status($p)['running']) $alive = true;
            if (($tree = $cache->load($key)) !== null) { $seen++; $this->assertNotEmpty($tree); }
        }
        foreach ($procs as $i => $p) { $err = stream_get_contents($pipes[$i][2]); proc_close($p); $this->assertSame('', $err); }
        $this->assertGreaterThan(0, $seen);
        $this->assertSame([], glob("$dir/*.tmp"), 'no temporary files left');
        $this->assertCount(1, glob("$dir/*.php"));
        $this->assertNotNull($cache->load($key));
    }

    public function testDefaultLocationResolution(): void
    {
        $save = [getenv('CHARM_JINJA_CACHE'), getenv('XDG_CACHE_HOME'), getenv('HOME')];
        try {
            putenv("CHARM_JINJA_CACHE={$this->tmp}/envdir");
            $this->assertSame("{$this->tmp}/envdir", FilesystemCache::defaultDirectory());
            putenv('CHARM_JINJA_CACHE=0');
            $this->assertNull(FilesystemCache::defaultDirectory());
            $this->assertSame('disabled', (new Environment())->cacheStatus());
            putenv('CHARM_JINJA_CACHE');
            putenv("XDG_CACHE_HOME={$this->tmp}/xdg");
            $this->assertSame("{$this->tmp}/xdg/charm/jinja", FilesystemCache::defaultDirectory());
            putenv('XDG_CACHE_HOME');
            putenv("HOME={$this->tmp}/home");
            $this->assertSame("{$this->tmp}/home/.cache/charm/jinja", FilesystemCache::defaultDirectory());
            putenv('HOME=/proc/nonexistent');   // not writable: the temp directory
            $this->assertSame(sys_get_temp_dir() . '/charm-jinja-' . posix_getuid(), FilesystemCache::defaultDirectory());
        } finally {
            foreach (['CHARM_JINJA_CACHE', 'XDG_CACHE_HOME', 'HOME'] as $i => $k) $save[$i] === false ? putenv($k) : putenv("$k={$save[$i]}");
        }
    }

    public function testUnwritableCacheFallsBackToMemory(): void
    {
        file_put_contents("{$this->tmp}/file", 'x');
        $env = new Environment(cache: "{$this->tmp}/file/sub");   // a directory below a file
        $this->assertSame('1', $env->fromString('{{ x }}')->render(['x' => 1]));
        $this->assertStringStartsWith('memory:', $env->cacheStatus());
        $this->assertSame('filesystem: ' . $this->tmp . '/cache', (new Environment(cache: "{$this->tmp}/cache"))->cacheStatus());
        $this->assertSame('disabled', (new Environment(cache: false))->cacheStatus());
    }

    public function testPsr16Cache(): void
    {
        if (!interface_exists(\Psr\SimpleCache\CacheInterface::class)) $this->markTestSkipped('psr/simple-cache is not installed');
        $psr = new Psr16Memory();
        $e1 = new Environment(cache: $psr);
        $this->assertSame('1', $e1->fromString('{{ x }}')->render(['x' => 1]));
        $this->assertCount(1, $psr->data);
        $key = array_key_first($psr->data);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.]{1,64}$/', $key);
        $this->assertStringStartsWith('<?php', $psr->data[$key]);
        $e2 = new Environment(cache: $psr);
        $this->assertSame('2', $e2->fromString('{{ x }}')->render(['x' => 2]));
        $e2->fromString('{{ x }}');
        $this->assertSame(1, $psr->gets - 1, 'one get for the second environment; then the in-process map');
        $this->assertSame('psr-16', $e2->cacheStatus());
    }
}
