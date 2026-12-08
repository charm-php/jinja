<?php
namespace Charm\Jinja;

/**
 * Settings and extensions shared by the templates it compiles.
 *
 *     $env = new Environment();
 *     $env->addFilter('shout', fn(string $s) => strtoupper($s) . '!');
 *     echo $env->fromString('{{ name | shout }}')->render(['name' => 'hi']);   // HI!
 *
 * Values passed to registered functions, filters and tests are plain PHP values (dicts as associative arrays, an undefined value as null);
 * what they return is imported the same way as a render() context.
 */
final class Environment
{
    /** @var array<string, \Closure> */
    public array $filters = [];
    /** @var array<string, \Closure> */
    public array $tests = [];
    /** @var array<string, mixed> */
    public array $globals = [];

    /**
     * @param bool $trimBlocks remove the first newline after a block tag (jinja2's trim_blocks)
     * @param bool $lstripBlocks remove the spaces and tabs before a block tag that starts a line (jinja2's lstrip_blocks)
     * @param bool $plainJson tojson as Hugging Face transformers has it: non-ASCII kept, keys unsorted, no HTML escaping
     *                        (jinja2's own: ASCII only, keys sorted, < > & ' written as < ...)
     */
    public function __construct(
        public readonly bool $trimBlocks = false,
        public readonly bool $lstripBlocks = false,
        public readonly bool $plainJson = false,
        public readonly ?Loader $loader = null,
        \Psr\SimpleCache\CacheInterface|string|false|null $cache = null,
        public readonly bool $autoReload = true,
        public readonly bool $strictReload = false,
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
        /** @var class-string<Undefined> what a name or attribute that does not exist is: Undefined, StrictUndefined, ChainableUndefined or DebugUndefined */
        public readonly string $undefined = Undefined::class,
        /** escape what {{ }} prints (HTML), except Markup and |safe */
        public readonly bool $autoescape = false,
        public readonly bool $keepTrailingNewline = false,
        public readonly string $blockStart = '{%',
        public readonly string $blockEnd = '%}',
        public readonly string $variableStart = '{{',
        public readonly string $variableEnd = '}}',
        public readonly string $commentStart = '{#',
        public readonly string $commentEnd = '#}',
        /** e.g. '#': a line starting with it (after spaces) is a {% statement %} */
        public readonly ?string $lineStatementPrefix = null,
        /** e.g. '##': the rest of the line is a comment */
        public readonly ?string $lineCommentPrefix = null,
        /** what "\n" in the template text becomes */
        public readonly string $newlineSequence = "\n",
    ) {
        if (!is_a($undefined, Undefined::class, true)) throw new \InvalidArgumentException('undefined: must be a subclass of ' . Undefined::class);
        $this->cache = match (true) {
            $cache === false => null,
            is_object($cache) => $cache,
            is_string($cache) => new FilesystemCache($cache),
            default => ($dir = FilesystemCache::defaultDirectory()) === null ? null : new FilesystemCache($dir),
        };
        $this->cacheDisabled = $cache === false || ($cache === null && getenv('CHARM_JINJA_CACHE') === '0');
    }

    public const VERSION = '0.1.0';

    private FilesystemCache|\Psr\SimpleCache\CacheInterface|null $cache;
    private bool $cacheDisabled;

    /** Where compiled templates are kept: "disabled", "filesystem: <dir>", "memory: <reason>" (the directory could not be written) or "psr-16" */
    public function cacheStatus(): string
    {
        return match (true) {
            $this->cache instanceof FilesystemCache => $this->cache->status(),
            $this->cache !== null => 'psr-16',
            $this->cacheDisabled => 'disabled',
            default => 'memory: no writable cache directory',
        };
    }

    /** @var array<string, Template> compiled templates by the hash of their source and options */
    private array $compiled = [];

    /**
     * An environment as transformers' apply_chat_template() has it: trim_blocks, lstrip_blocks, the plain tojson, and the globals
     * raise_exception(message) and strftime_now(format).
     * @param ?\DateTimeImmutable $now what strftime_now() formats (null: the time of the call)
     */
    public static function huggingFace(?\DateTimeImmutable $now = null): self
    {
        $env = new self(true, true, true);
        $env->addGlobal('raise_exception', fn($message = '') => throw new TemplateError((string)$message));
        $env->addGlobal('strftime_now', fn($format) => Runtime::strftime((string)$format, $now ?? new \DateTimeImmutable()));
        return $env;
    }

    /** A function for {{ f(x) }}; or any other value, for {{ name }} */
    public function addGlobal(string $name, mixed $value): static
    {
        $this->globals[$name] = Runtime::import($value);
        return $this;
    }

    /** A filter: fn($value, ...$arguments) for {{ value | name(...$arguments) }}; keyword arguments arrive as named arguments */
    public function addFilter(string $name, \Closure $filter): static
    {
        $this->filters[$name] = $filter;
        return $this;
    }

    /** A test: fn($value, ...$arguments): bool for {% if value is name(...$arguments) %} */
    public function addTest(string $name, \Closure $test): static
    {
        $this->tests[$name] = $test;
        return $this;
    }

    /**
     * Compile a template. The same source gives the same Template object, so calling this for every render costs a hash.
     * @throws TemplateError on a syntax error
     */
    public function fromString(string $source): Template
    {
        $key = sha1(self::VERSION . $this->options() . "\0string\0" . $source);
        return $this->compiled[$key] ??= $this->compile($key, fn() => $source);
    }

    /**
     * The named template from the loader. A loader that is Stamped is asked only for a stamp (a stat), and the source is read only
     * when the template has changed or has not been compiled before.
     * @return ?Template null if it is missing and $ignoreMissing is true
     * @throws TemplateError
     */
    public function load(string $name, bool $ignoreMissing = false): ?Template
    {
        $loader = $this->loader;
        if ($loader instanceof Stamped && !$this->strictReload) {
            $stamp = $this->autoReload ? $loader->stamp($name) : '';
            if ($stamp === null) return $ignoreMissing ? null : throw new TemplateNotFound("Template '$name' not found");
            $key = sha1(self::VERSION . $this->options() . "\0file\0" . $loader->identity() . "\0$name\0$stamp");
            return $this->compiled[$key] ??= $this->compile($key, fn() => $loader->source($name) ?? throw new TemplateNotFound("Template '$name' not found"));
        }
        $source = $loader?->source($name);
        if ($source === null) {
            if ($ignoreMissing) return null;
            throw new TemplateNotFound("Template '$name' not found" . ($loader === null ? ' (the environment has no loader)' : ''));
        }
        return $this->fromString($source);
    }

    private function options(): string
    {
        static $code;   // (the generated code depends on the compiler and the parser: a changed file, a new key)
        $code ??= filemtime(__DIR__ . '/Compiler.php') . filemtime(__DIR__ . '/Parser.php') . filemtime(__DIR__ . '/Expr.php');
        return "php2$code" . ($this->trimBlocks ? 't' : 'f') . ($this->lstripBlocks ? 't' : 'f') . ($this->autoescape ? 't' : 'f') . ($this->keepTrailingNewline ? 't' : 'f')
            . md5(json_encode([$this->blockStart, $this->blockEnd, $this->variableStart, $this->variableEnd, $this->commentStart, $this->commentEnd, $this->lineStatementPrefix, $this->lineCommentPrefix, $this->newlineSequence, $this->undefined, array_keys($this->filters), array_keys($this->tests)]));
    }

    private function compile(string $key, \Closure $source): Template
    {
        $cache = $this->cache;
        $set = null;
        if ($cache instanceof FilesystemCache) {
            $set = $cache->load($key);
        } elseif ($cache !== null) {   // (PSR-16: the PHP source, evaluated once per process)
            $php = $cache->get('charm_jinja_' . $key);
            $set = is_string($php) ? eval(substr($php, 5)) : null;
        }
        if (!is_array($set)) {
            $parser = new Parser($source(), $this);
            $tree = $parser->parse();
            $php = (new Compiler())->generate($tree, $this->autoescape || $parser->usesAutoescape, array_keys($this->filters), array_keys($this->tests));
            $this->logger?->debug('charm/jinja: compiled a template', ['key' => $key]);
            if ($cache instanceof FilesystemCache) {
                $before = $cache->status();
                $cache->store($key, $php);
                if ($cache->status() !== $before) $this->logger?->warning('charm/jinja: the cache cannot be written, templates are kept in memory only (' . $cache->status() . ')');
            } elseif ($cache !== null) {
                $cache->set('charm_jinja_' . $key, $php);
            }
            $set = eval(substr($php, 5));
        }
        return new Template($this, $set['body'], $set['blocks']);
    }
}
