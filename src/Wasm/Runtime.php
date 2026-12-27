<?php
/**
 * The WebAssembly module of rust-css-parser (@tbela99/rust-css-parser-wasm), run by wasmtime through FFI: the runtime
 * of the functions and of the classes of the package, the port of the runtime of the extension (src/src/runtime.rs).
 *
 * The module exports a call interface: a call is encoded in an exchange buffer of its memory (css_buffer()), run by
 * css_call(), and its result is encoded in the same buffer. The module calls the PHP callbacks (visitors, load, ...)
 * through the function it imports, css_host(). The calls and the callbacks whose arguments are node ids (the visitors, the
 * methods of the arenas) pass them as numbers, nothing is encoded: css_direct() and css_host_direct(). The columns of the
 * arenas are read and written in the memory of the module (css_column_ptr()), by the column methods and by the walkers.
 */

declare(strict_types=1);

namespace TBela\CSS\Wasm;

use Closure;
use FFI;
use FFI\CData;
use Generator;
use InvalidArgumentException;
use JsonSerializable;
use ReflectionClass;
use RuntimeException;
use TBela\CSS\AstArena;
use TBela\CSS\AstArenaNode;
use TBela\CSS\CircularImportException;
use TBela\CSS\CssException;
use TBela\CSS\SourceMap;
use Throwable;
use Traversable;
use WeakMap;
use WeakReference;

/**
 * @internal
 */
final class Runtime
{
    /** the version of the module (@tbela99/rust-css-parser-wasm): the version of the extension */
    public const MODULE_VERSION = '2.7.0';

    /** the version of wasmtime: the structures below are the ones of this version */
    public const WASMTIME_VERSION = '48.0.11';

    private const CDEF = <<<'C'
typedef struct wasm_engine_t wasm_engine_t;
typedef struct wasmtime_store wasmtime_store_t;
typedef struct wasmtime_context wasmtime_context_t;
typedef struct wasmtime_module wasmtime_module_t;
typedef struct wasmtime_linker wasmtime_linker_t;
typedef struct wasmtime_error wasmtime_error_t;
typedef struct wasmtime_caller wasmtime_caller_t;
typedef struct wasm_trap_t wasm_trap_t;
typedef struct wasm_valtype_t wasm_valtype_t;
typedef struct wasm_functype_t wasm_functype_t;
typedef struct { size_t size; char *data; } wasm_byte_vec_t;
typedef struct { size_t size; wasm_valtype_t **data; } wasm_valtype_vec_t;
typedef struct { uint64_t store_id; void *p; } wasmtime_func_t;
typedef struct { uint64_t store_id; uint32_t p1; uint32_t pad1; uint32_t p2; uint32_t pad2; } wasmtime_memory_t;
typedef struct { uint64_t store_id; size_t p; } wasmtime_instance_t;
typedef struct { uint8_t kind; union { wasmtime_func_t func; wasmtime_memory_t memory; uint8_t raw[24]; } of; } wasmtime_extern_t;
typedef struct { uint8_t kind; union { int32_t i32; int64_t i64; float f32; double f64; uint8_t raw[24]; } of; } wasmtime_val_t;
typedef wasm_trap_t *(*wasmtime_func_callback_t)(void *env, wasmtime_caller_t *caller, const wasmtime_val_t *args, size_t nargs, wasmtime_val_t *results, size_t nresults);

wasm_engine_t *wasm_engine_new(void);
wasmtime_store_t *wasmtime_store_new(wasm_engine_t *engine, void *data, void (*finalizer)(void *));
wasmtime_context_t *wasmtime_store_context(wasmtime_store_t *store);
wasmtime_context_t *wasmtime_caller_context(wasmtime_caller_t *caller);
// const char *: FFI passes the bytes of a PHP string to a char pointer, without a copy
wasmtime_error_t *wasmtime_module_new(wasm_engine_t *engine, const char *wasm, size_t len, wasmtime_module_t **ret);
wasmtime_linker_t *wasmtime_linker_new(wasm_engine_t *engine);
wasmtime_error_t *wasmtime_linker_define_func(wasmtime_linker_t *linker, const char *module, size_t module_len, const char *name, size_t name_len, const wasm_functype_t *ty, wasmtime_func_callback_t cb, void *data, void (*finalizer)(void *));
wasmtime_error_t *wasmtime_linker_instantiate(const wasmtime_linker_t *linker, wasmtime_context_t *store, const wasmtime_module_t *module, wasmtime_instance_t *instance, wasm_trap_t **trap);
bool wasmtime_instance_export_get(wasmtime_context_t *store, const wasmtime_instance_t *instance, const char *name, size_t name_len, wasmtime_extern_t *item);
wasmtime_error_t *wasmtime_func_call(wasmtime_context_t *store, const wasmtime_func_t *func, const wasmtime_val_t *args, size_t nargs, wasmtime_val_t *results, size_t nresults, wasm_trap_t **trap);
uint8_t *wasmtime_memory_data(const wasmtime_context_t *store, const wasmtime_memory_t *memory);
size_t wasmtime_memory_data_size(const wasmtime_context_t *store, const wasmtime_memory_t *memory);
wasm_valtype_t *wasm_valtype_new(uint8_t kind);
void wasm_valtype_vec_new(wasm_valtype_vec_t *out, size_t size, wasm_valtype_t *const data[]);
void wasm_valtype_vec_new_empty(wasm_valtype_vec_t *out);
wasm_functype_t *wasm_functype_new(wasm_valtype_vec_t *params, wasm_valtype_vec_t *results);
wasmtime_error_t *wasmtime_module_serialize(const wasmtime_module_t *module, wasm_byte_vec_t *ret);
wasmtime_error_t *wasmtime_module_deserialize_file(wasm_engine_t *engine, const char *path, wasmtime_module_t **ret);
void wasmtime_error_message(const wasmtime_error_t *error, wasm_byte_vec_t *message);
void wasmtime_error_delete(wasmtime_error_t *error);
void wasm_trap_message(const wasm_trap_t *trap, wasm_byte_vec_t *message);
void wasm_trap_delete(wasm_trap_t *trap);
void wasm_byte_vec_delete(wasm_byte_vec_t *vec);
C;

    /** the C type, the size and the pack() format of the columns of the arenas, by index */
    private const COLUMN_TYPES = [
        ['uint8_t', 1, 'C'], ['uint32_t', 4, 'V'], ['uint32_t', 4, 'V'], ['uint32_t', 4, 'V'], ['uint32_t', 4, 'V'],
        ['uint32_t', 4, 'V'], ['uint32_t', 4, 'V'], ['uint32_t', 4, 'V'], ['uint32_t', 4, 'V'], ['uint32_t', 4, 'V'],
        ['double', 8, 'e'], ['uint32_t', 4, 'V'], ['uint32_t', 4, 'V'], ['uint8_t', 1, 'C'], ['uint64_t', 8, 'P'],
    ];

    private const I32 = 0;
    private const F64 = 3;

    /** the integers returned as a number by the direct calls */
    private const MAX_INTEGER = 4503599627370496;

    /** the values of the results of the direct calls lower than 4: undefined, null, false, true */
    private const SCALARS = [null, null, false, true];

    private static ?self $instance = null;
    /** the file of the compiled module, null when the cache is disabled */
    private static ?string $cacheFile = null;
    /** @var array{wasmtime?: string, module?: string, cache?: string|false|null} */
    private static array $settings = [];

    private FFI $ffi;
    /** the store, or the context of the caller of a callback while it runs: null until the callback calls the module */
    private ?CData $context;
    /** the caller of the callback that runs, its context is read when the callback calls the module (context()) */
    private ?CData $caller = null;
    /**
     * @var array<int, AstArena> the arenas given to the callbacks during a call, by handle: one object for the callbacks of
     * the call (the visitors of a parse), released when the call ends
     */
    private array $callArenas = [];
    private CData $memory;
    /** @var array<string, CData> the functions exported by the module (their address) */
    private array $exports = [];
    /**
     * the arguments, the result and the trap of the calls of the exported functions: wasmtime copies the arguments when
     * the call starts and writes the result when it ends, the calls made by a callback use the same ones
     */
    private CData $params;
    private CData $results;
    private CData $trap;
    /** a trap is read: the module is not called again for its message */
    private bool $trapping = false;
    private CData $trapAddress;
    /** the arguments and the result as a list of integers and of floats: the values of a wasmtime_val_t */
    private CData $paramInts;
    private CData $paramFloats;
    private CData $resultInts;
    private CData $resultFloats;
    /** the number of calls of the module: the views of the columns are checked after a call */
    private int $epoch = 0;
    /** @var array<int, array{epoch: int, base: CData, generation: CData, value: int, columns: array<int, array{CData, int}>}> */
    private array $views = [];
    /** @var array<string, int> the codes of the methods of the direct calls */
    private array $methods = [];
    /** @var list<string> the keys of the plain nodes, by index */
    private array $plainKeys = [];
    /** the functions imported by the module: kept alive as long as the module */
    private array $imports = [];

    /** @var array<int, callable> the PHP callbacks, by id */
    private array $callbacks = [];
    /** @var array<int, int> the ids of the callbacks, by object id */
    private array $callbackIds = [];
    /** @var array<int, string> the names of the callbacks (the visitors), by object id */
    private array $callbackNames = [];
    /** the depth of the calls: a callback calls the module again */
    private int $depth = 0;
    /** the tasks that are not finished: their callbacks (visitors, loaders) are kept */
    private int $holds = 0;
    /** the exception thrown by a callback: thrown again when the call fails */
    private ?Throwable $exception = null;
    /** @var WeakMap<AstArena, int> the handles of the arena objects */
    private WeakMap $handles;
    /** @var array<int, WeakReference<AstArena>> the arena objects, by handle */
    private array $arenas = [];
    /** an arena object created by new AstArena(): the object of the next arena handle */
    private ?AstArena $adopted = null;
    /** @var array<int, true> the arenas released during a call: their handles are released after it */
    private array $releasedArenas = [];
    private ?Closure $loader = null;

    /**
     * The settings of the module, before its first use. Every setting has a default:
     *
     * - wasmtime: the C API of wasmtime (libwasmtime.so, libwasmtime.dylib or wasmtime.dll). The environment variable
     *   CSS_WASM_WASMTIME, or lib/ of the package (bin/css-wasm-install)
     * - module: css_parser.wasm. The environment variable CSS_WASM_MODULE, or the module of the package (dist/)
     * - cache: the directory of the compiled module, false to compile the module on every request. The environment
     *   variable CSS_WASM_CACHE (0, false or off disable the cache), or a directory of the temporary directory, private to
     *   the user (css-wasm-<user id>)
     *
     * @param array{wasmtime?: string, module?: string, cache?: string|false|null} $settings
     */
    public static function configure(array $settings): void
    {
        $unknown = array_diff(array_keys($settings), ['wasmtime', 'module', 'cache']);

        if ($unknown !== []) {
            throw new InvalidArgumentException('unknown setting: ' . implode(', ', $unknown));
        }

        if (self::$instance !== null) {
            throw new RuntimeException('the module is loaded: configure() is called before the first call');
        }

        self::$settings = $settings + self::$settings;
    }

    /** the runtime: the module is loaded by the first call */
    public static function get(): self
    {
        if (self::$instance === null) {
            $root = dirname(__DIR__, 2);
            $library = self::$settings['wasmtime'] ?? (getenv('CSS_WASM_WASMTIME') ?: $root . '/lib/' . match (PHP_OS_FAMILY) {
                'Windows' => 'wasmtime.dll',
                'Darwin' => 'libwasmtime.dylib',
                default => 'libwasmtime.so',
            });
            $module = self::$settings['module'] ?? (getenv('CSS_WASM_MODULE') ?: $root . '/dist/css_parser.wasm');

            if (array_key_exists('cache', self::$settings)) {
                $cache = self::$settings['cache'];
            } else {
                $cache = getenv('CSS_WASM_CACHE');
                $cache = match (true) {
                    $cache === false || $cache === '' => null,
                    in_array(strtolower($cache), ['0', 'false', 'off', 'no'], true) => false,
                    default => $cache,
                };
            }

            self::$cacheFile = $cache === false ? null : self::cacheFile($cache ?? self::cacheDirectory(), $library, $module);
            self::$instance = new self($library, $module, self::$cacheFile);
        }

        return self::$instance;
    }

    /** the file of the compiled module of the loaded module, null when the cache is disabled */
    public static function compiledModule(): ?string
    {
        return self::$cacheFile;
    }

    /** the default directory of the compiled module: private to the user */
    public static function cacheDirectory(): string
    {
        $user = function_exists('posix_geteuid') ? (string) posix_geteuid() : preg_replace('/[^\w.-]/', '_', get_current_user());

        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'css-wasm-' . $user;
    }

    /**
     * the file of the compiled module in a directory: the name changes with the module and with wasmtime. The compiled
     * module is machine code: the directory is created private to the user, and it is not used when another user can
     * write it
     */
    private static function cacheFile(string $directory, string $library, string $module): ?string
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            trigger_error("css-wasm: the cache directory '$directory' cannot be created, the module is compiled on every request", E_USER_WARNING);

            return null;
        }

        clearstatcache(true, $directory);

        $private = !is_link($directory) && (PHP_OS_FAMILY === 'Windows' || ((fileperms($directory) & 0o022) === 0 && (!function_exists('posix_geteuid') || fileowner($directory) === posix_geteuid())));

        if (!$private) {
            trigger_error("css-wasm: the cache directory '$directory' can be written by another user, the module is compiled on every request", E_USER_WARNING);

            return null;
        }

        $key = implode('|', [self::MODULE_VERSION, PHP_INT_SIZE, PHP_OS_FAMILY, php_uname('m'), realpath($module) ?: $module, @filesize($module), @filemtime($module), realpath($library) ?: $library, @filesize($library), @filemtime($library)]);

        return $directory . DIRECTORY_SEPARATOR . 'css_parser-' . self::MODULE_VERSION . '-' . substr(hash('xxh128', $key), 0, 16) . '.cwasm';
    }

    /**
     * @param string $library the C API of wasmtime
     * @param string $module css_parser.wasm
     * @param string|null $cache the file of the compiled module: compiled and written when it is missing or cannot be
     * loaded (another version of wasmtime)
     */
    private function __construct(string $library, string $module, ?string $cache)
    {
        // "preload" enables FFI in the CLI and in the preloaded scripts only
        if (!extension_loaded('ffi')) {
            throw new RuntimeException('css-wasm: the FFI extension is not loaded');
        }

        $enable = strtolower((string) ini_get('ffi.enable'));

        if (!in_array($enable, ['1', 'true', 'on', 'yes'], true) && !($enable === 'preload' && PHP_SAPI === 'cli')) {
            throw new RuntimeException("css-wasm: FFI is disabled (ffi.enable=$enable): set ffi.enable=true in php.ini");
        }

        if (!is_file($library)) {
            throw new RuntimeException("css-wasm: $library is missing: run vendor/bin/css-wasm-install, or set the wasmtime setting (TBela\\CSS\\Wasm\\Runtime::configure())");
        }

        if (!is_file($module)) {
            throw new RuntimeException("css-wasm: the module $module is missing: run vendor/bin/css-wasm-install, or set the module setting (TBela\\CSS\\Wasm\\Runtime::configure())");
        }

        $this->handles = new WeakMap();
        $this->ffi = FFI::cdef(self::CDEF, $library);
        $ffi = $this->ffi;

        $engine = $ffi->wasm_engine_new();
        $store = $ffi->wasmtime_store_new($engine, null, null);
        $this->context = $ffi->wasmtime_store_context($store);

        $compiled = $ffi->new('wasmtime_module_t*');
        $error = $cache !== null && is_file($cache) ? $ffi->wasmtime_module_deserialize_file($engine, $cache, FFI::addr($compiled)) : false;

        if ($error !== null) {
            // no cache file, or a file that cannot be loaded: the module is compiled
            if ($error instanceof CData) {
                $ffi->wasmtime_error_delete($error);
            }

            $bytes = file_get_contents($module);
            $this->check($ffi->wasmtime_module_new($engine, $bytes, strlen($bytes), FFI::addr($compiled)));

            if ($cache !== null) {
                $serialized = $ffi->new('wasm_byte_vec_t');
                $this->check($ffi->wasmtime_module_serialize($compiled, FFI::addr($serialized)));
                // a temporary file, then renamed: the other processes never read a partial file
                $temporary = $cache . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';

                if (@file_put_contents($temporary, FFI::string($serialized->data, $serialized->size)) !== false) {
                    @chmod($temporary, 0600);

                    if (!@rename($temporary, $cache)) {
                        @unlink($temporary);
                    }
                }

                $ffi->wasm_byte_vec_delete(FFI::addr($serialized));
            }
        }

        // the functions imported by the module: the clock and the callbacks
        $linker = $ffi->wasmtime_linker_new($engine);
        $this->define($linker, 'css_now', [], [self::F64], function ($env, $caller, $args, $nargs, $results) {
            $results[0]->kind = self::F64;
            $results[0]->of->f64 = hrtime(true) / 1e6;

            return null;
        });
        $this->define($linker, 'css_host', [self::I32], [self::I32], function ($env, $caller, $args, $nargs, $results) {
            // a callback calls the module again (the arena methods, ...) through the context of the caller, read when it
            // is needed. the module may have grown the arena since the last callback: the columns are checked again
            $context = $this->context;
            $previous = $this->caller;
            $this->context = null;
            $this->caller = $caller;
            $this->epoch++;

            try {
                $length = $this->host($args[0]->of->i32 & 0xFFFFFFFF);
            } finally {
                $this->context = $context;
                $this->caller = $previous;
            }

            $results[0]->kind = self::I32;
            $results[0]->of->i32 = $length;

            return null;
        });

        $this->define($linker, 'css_host_direct', [self::I32, self::I32, self::I32, self::I32], [self::F64], function ($env, $caller, $args, $nargs, $results) {
            $values = $this->ffi->cast('int32_t *', $args);
            $context = $this->context;
            $previous = $this->caller;
            $this->context = null;
            $this->caller = $caller;
            $this->epoch++;

            try {
                $result = $this->hostDirect($values[2] & 0xFFFFFFFF, $values[10] & 0xFFFFFFFF, $values[18] & 0xFFFFFFFF, $values[26] & 0xFFFFFFFF);
            } finally {
                $this->context = $context;
                $this->caller = $previous;
            }

            $results[0]->kind = self::F64;
            $results[0]->of->f64 = $result;

            return null;
        });

        $this->params = $ffi->new('wasmtime_val_t[4]');
        $this->results = $ffi->new('wasmtime_val_t[1]');
        $this->trap = $ffi->new('wasm_trap_t*');
        $this->trapAddress = FFI::addr($this->trap);
        // a wasmtime_val_t is 32 bytes: the kind, then the value at the offset 8
        $this->paramInts = $ffi->cast('int32_t[32]', $this->params);
        $this->paramFloats = $ffi->cast('double[16]', $this->params);
        $this->resultInts = $ffi->cast('int32_t[8]', $this->results);
        $this->resultFloats = $ffi->cast('double[4]', $this->results);

        $instance = $ffi->new('wasmtime_instance_t');
        $trap = $ffi->new('wasm_trap_t*');
        $this->check($ffi->wasmtime_linker_instantiate($linker, $this->context, $compiled, FFI::addr($instance), FFI::addr($trap)), $trap);

        $item = $ffi->new('wasmtime_extern_t');

        foreach (['memory', 'css_buffer', 'css_call', 'css_output_take', 'css_output_ptr', 'css_output_free', 'css_column_ptr', 'css_column_len', 'css_generation_ptr', 'css_direct'] as $name) {
            if (!$ffi->wasmtime_instance_export_get($this->context, FFI::addr($instance), $name, strlen($name), FFI::addr($item))) {
                throw new RuntimeException("css-wasm: $module does not export $name");
            }

            if ($name === 'memory') {
                $this->memory = $ffi->new('wasmtime_memory_t');
                FFI::memcpy($this->memory, $item->of->memory, FFI::sizeof($this->memory));
            } else {
                $function = $ffi->new('wasmtime_func_t');
                FFI::memcpy($function, $item->of->func, FFI::sizeof($function));
                // the address does not hold the structure
                $this->imports[] = $function;
                $this->exports[$name] = FFI::addr($function);
            }
        }

        // the messages of the panics (css_panic_ptr()): the module stops in the middle of a call, the message of the trap
        // tells why
        foreach (['css_init', 'css_panic_ptr', 'css_panic_len'] as $name) {
            if ($ffi->wasmtime_instance_export_get($this->context, FFI::addr($instance), $name, strlen($name), FFI::addr($item))) {
                $function = $ffi->new('wasmtime_func_t');
                FFI::memcpy($function, $item->of->func, FFI::sizeof($function));
                $this->imports[] = $function;
                $this->exports[$name] = FFI::addr($function);
            }
        }

        if (isset($this->exports['css_init'])) {
            $this->invoke('css_init');
        }
    }

    // ---- calls ------------------------------------------------------------------------------------------------------

    /**
     * call a function of the bindings: [method, ...arguments]. An error is a CssException, the exception of a callback
     * that made the call fail is thrown again
     */
    public function call(string $method, mixed ...$args): mixed
    {
        // the request: a list of chunks, the PHP strings themselves (no copy) and their headers
        $chunks = [];
        $length = $this->encode([$method, ...$args], $chunks);
        $this->write($chunks, $length);
        $this->depth++;

        try {
            $result = $this->response($this->invoke('css_call', $length));
        } finally {
            $this->depth--;
        }

        $exception = null;

        if ($this->depth === 0) {
            $exception = $this->exception;
            $this->exception = null;
            $this->releaseCallbacks();
            // the arenas of the callbacks that nothing else holds are released
            $this->callArenas = [];
            $this->releaseHandles();
        }

        if ($result instanceof ErrorValue) {
            throw $exception ?? self::error($result->message);
        }

        return $result;
    }

    /** the error of a call: a circular import has its own class */
    private static function error(string $message): CssException
    {
        return str_starts_with($message, 'circular @import: ') ? new CircularImportException($message) : new CssException($message);
    }

    /**
     * call a method of an arena with one or two numbers (node ids, string ids): the arguments and the small results are
     * numbers, nothing is encoded
     */
    public function direct(string $name, AstArena $arena, int $a, ?int $b = null): mixed
    {
        $method = $this->methods[$name] ?? null;

        if ($method === null) {
            $this->plainKeys = $this->plainKeys ?: $this->call('plainKeys');
            $method = $this->methods[$name] = $this->call('directMethod', $name);
        }

        $handle = $this->handle($arena);
        $params = $this->params;
        $params[0]->kind = $params[1]->kind = self::I32;
        $params[2]->kind = $params[3]->kind = self::F64;
        $this->paramInts[2] = $method;
        $this->paramInts[10] = $handle;
        $this->paramFloats[9] = $a;
        $this->paramFloats[13] = $b ?? NAN;
        $this->epoch++;
        $this->depth++;

        try {
            $error = $this->ffi->wasmtime_func_call($this->context ?? $this->callerContext(), $this->exports['css_direct'], $params, 4, $this->results, 1, $this->trapAddress);
            $this->check($error, $this->trap);
            $number = $this->resultFloats[1];
            $result = match (true) {
                $number >= 4 => (int) $number - 4,
                $number >= 0 => self::SCALARS[(int) $number],
                default => $this->response((int) -$number),
            };
        } finally {
            $this->depth--;
        }

        if ($this->depth === 0 && ($this->releasedArenas !== [] || $this->exception !== null || $this->callArenas !== [])) {
            $this->exception = null;
            $this->callArenas = [];
            $this->releaseHandles();
        }

        if ($result instanceof ErrorValue) {
            throw self::error($result->message);
        }

        return $result;
    }

    /** run several calls as one: the callbacks are kept until the last one (parse, then poll) */
    public function scope(Closure $calls): mixed
    {
        $this->holds++;

        try {
            return $calls();
        } finally {
            $this->holds--;

            if ($this->depth === 0) {
                $this->exception = null;
                $this->releaseCallbacks();
            }
        }
    }

    /** an async call of the bindings (parse, transform): the PHP callbacks are synchronous, the task completes */
    public function run(string $method, mixed $input, array $options): mixed
    {
        // windows: the paths of the options are written /c/path for the module
        $options = Path::options($options);

        return $this->scope(function () use ($method, $input, $options): mixed {
            $task = $this->call($method, $input, $options);

            for (;;) {
                $state = $this->call('poll', $task);

                if (!empty($state['done'])) {
                    return $state['value'];
                }

                // a pending promise is an error
                if (empty($state['pending'])) {
                    throw new CssException('the task is pending');
                }

                foreach ($state['pending'] as $id) {
                    $this->call('settle', $id, false, 'a promise was returned to PHP');
                }
            }
        });
    }

    /** the name of a callback, read by the module: "All" for a callable visitor */
    public function name(object $callback, string $name): void
    {
        $this->callbackNames[spl_object_id($callback)] = $name;
    }

    /** the default loader, TBela\CSS\load() */
    public function loader(): Closure
    {
        return $this->loader ??= \TBela\CSS\load(...);
    }

    /**
     * a result object (ParseResult, RenderResult, TransformResult) of its entries
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function result(string $class, array $entries): object
    {
        $result = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        (function () use ($entries): void {
            $this->entries = $entries;
        })->call($result);

        return $result;
    }

    // ---- arenas -----------------------------------------------------------------------------------------------------

    /** the handle of an arena object */
    public function handle(AstArena $arena): int
    {
        return $this->handles[$arena] ?? throw new CssException('the arena is released');
    }

    /** a new arena, its object is $arena (new AstArena()) */
    public function adopt(AstArena $arena, int $size): void
    {
        $this->adopted = $arena;

        try {
            $this->call('newArena', $size);
        } finally {
            $this->adopted = null;
        }
    }

    /** the object of an arena handle: one object by handle */
    public function arena(int $handle): AstArena
    {
        $arena = ($this->arenas[$handle] ?? null)?->get();

        if ($arena === null) {
            // a handle released during a call and returned again keeps its arena
            unset($this->releasedArenas[$handle]);
            $arena = $this->adopted ?? (new ReflectionClass(AstArena::class))->newInstanceWithoutConstructor();
            $this->adopted = null;
            $this->handles[$arena] = $handle;
            $this->arenas[$handle] = WeakReference::create($arena);

            // the callbacks of the call get the same object
            if ($this->depth > 0) {
                $this->callArenas[$handle] = $arena;
            }
        }

        return $arena;
    }

    /** an arena object is released: its handle is released, after the call that runs */
    public function release(AstArena $arena): void
    {
        $handle = $this->handles[$arena] ?? null;

        if ($handle === null) {
            return;
        }

        unset($this->arenas[$handle], $this->handles[$arena]);
        $this->releasedArenas[$handle] = true;

        if ($this->depth === 0) {
            $this->releaseHandles();
        }
    }

    /** a cell of a column of an arena, written when a value is given (0 out of the arena) */
    public function cell(int $handle, int $column, int $id, int|float|null $value = null): int|float
    {
        [$cells, $length] = $this->view($handle, $column);

        if ($id < 0 || $id >= $length) {
            return 0;
        }

        if ($value !== null) {
            $cells[$id] = $value;
        }

        return $cells[$id];
    }

    /**
     * the view of a column of an arena: its address and its length. It is valid until the next call of the module: the
     * memory of the module may move, the arena may grow
     *
     * @return array{CData, int}
     */
    private function view(int $handle, int $column): array
    {
        $views = $this->views[$handle] ?? null;

        if ($views === null || $views['epoch'] !== $this->epoch) {
            $base = $this->data();

            // the generation of an arena changes when its columns are allocated again
            if ($views === null || $views['base'] != $base || $views['generation'][0] !== $views['value']) {
                $generation = $this->ffi->cast('uint32_t *', $base + $this->invoke('css_generation_ptr', $handle));
                $views = ['epoch' => 0, 'base' => $base, 'generation' => $generation, 'value' => $generation[0], 'columns' => []];
            }

            $views['epoch'] = $this->epoch;
            $this->views[$handle] = $views;
        }

        if (!isset($views['columns'][$column])) {
            [$type] = self::COLUMN_TYPES[$column];
            $length = $this->invoke('css_column_len', $handle, $column);
            $cells = $this->ffi->cast("$type *", $views['base'] + $this->invoke('css_column_ptr', $handle, $column));
            // these calls do not change the arena
            $this->views[$handle]['columns'][$column] = [$cells, $length];
            $this->views[$handle]['epoch'] = $this->epoch;

            return [$cells, $length];
        }

        return $views['columns'][$column];
    }

    /** the number of calls of the module: the columns returned by columns() are valid until it changes */
    public function epoch(): int
    {
        return $this->epoch;
    }

    /** the epoch by reference: the arenas and the walkers compare it with the one of their columns without a call */
    public function &epochReference(): int
    {
        return $this->epoch;
    }

    /** the address of the memory of the module: the columns move when it changes */
    public function memoryBase(): CData
    {
        return $this->data();
    }

    /**
     * the first columns of an arena, for its column methods: their cells, the number of cells (the shortest column), the
     * generation counter of the arena and its value. They are valid while the memory and the generation do not change
     *
     * @return array{int, CData, int, list<CData>}
     */
    public function cells(AstArena $arena, int $count): array
    {
        $handle = $this->handle($arena);
        $cells = [];
        $length = PHP_INT_MAX;

        for ($column = 0; $column < $count; $column++) {
            [$cells[], $columnLength] = $this->view($handle, $column);
            $length = min($length, $columnLength);
        }

        $generation = $this->views[$handle]['generation'];

        return [$length === PHP_INT_MAX ? 0 : $length, $generation, $generation[0], $cells];
    }

    /**
     * the cells of columns of an arena, for the walkers: they are valid while epoch() does not change
     *
     * @param list<int> $columns
     * @return list<CData>
     */
    public function columns(AstArena $arena, array $columns): array
    {
        $handle = $this->handle($arena);

        return array_map(fn (int $column): CData => $this->view($handle, $column)[0], $columns);
    }

    /** a column of an arena: a copy */
    public function column(int $handle, int $column): array
    {
        [, $size, $format] = self::COLUMN_TYPES[$column];
        $length = $this->invoke('css_column_len', $handle, $column);

        return $length === 0 ? [] : array_values(unpack("$format*", FFI::string($this->data() + $this->invoke('css_column_ptr', $handle, $column), $length * $size)));
    }

    // ---- private ----------------------------------------------------------------------------------------------------

    private function releaseCallbacks(): void
    {
        if ($this->holds === 0) {
            $this->callbacks = $this->callbackIds = $this->callbackNames = [];
        }
    }

    /** release the handles of the arenas released during a call */
    private function releaseHandles(): void
    {
        while ($this->releasedArenas !== []) {
            $arenas = array_keys($this->releasedArenas);
            $this->releasedArenas = [];
            $this->depth++;

            try {
                foreach ($arenas as $handle) {
                    // the handle is used again by another arena
                    unset($this->views[$handle]);
                    $this->call('freeArena', $handle);
                }
            } finally {
                $this->depth--;
            }
        }
    }

    /**
     * run a PHP callback for the module: the request [callback id, arena, ...arguments] is in the exchange buffer, the
     * result is written in the exchange buffer. Returns its length
     */
    private function host(int $length): int
    {
        try {
            $request = $this->response($length);
            [$id, $arena] = $request;
            $args = array_slice($request, 2);
            $callback = $this->callbacks[$id] ?? throw new RuntimeException("unknown callback $id");

            return $this->respond($arena === null ? $callback(...$args) : $callback($arena, ...$args));
        } catch (Throwable $error) {
            return $this->respondError($error);
        }
    }

    /**
     * run a PHP callback that receives a node (a visitor, the predicate of find()) for the module: callback(arena, a), or
     * callback(arena, a, b) when b is not 0. The small results are returned as a number, see direct()
     */
    private function hostDirect(int $id, int $handle, int $a, int $b): int|float
    {
        try {
            $callback = $this->callbacks[$id] ?? throw new RuntimeException("unknown callback $id");

            if ($handle === 0) {
                $result = $b === 0 ? $callback($a) : $callback($a, $b);
            } else {
                // the object of the arena, without a call when it is known
                $arena = ($this->arenas[$handle] ?? null)?->get() ?? $this->arena($handle);
                $result = $b === 0 ? $callback($arena, $a) : $callback($arena, $a, $b);
            }

            if ($result === null) {
                return 1;
            }

            if (is_int($result) && $result >= 0 && $result < self::MAX_INTEGER) {
                return $result + 4;
            }

            if (is_bool($result)) {
                return $result ? 3 : 2;
            }

            return -$this->respond($result);
        } catch (Throwable $error) {
            return -$this->respondError($error);
        }
    }

    /** write the result of a callback in the exchange buffer, return its length */
    private function respond(mixed $result): int
    {
        $chunks = [];
        $length = $this->encode($result, $chunks);
        $this->write($chunks, $length);

        return $length;
    }

    /** the exception of a callback: the first one is thrown again when the call fails */
    private function respondError(Throwable $error): int
    {
        $this->exception ??= $error;
        $message = $error->getMessage();
        $this->write(["\x0d" . pack('V', strlen($message)), $message], $length = 5 + strlen($message));

        return $length;
    }

    /** write chunks in the exchange buffer */
    private function write(array $chunks, int $length): void
    {
        FFI::memcpy($this->data() + $this->invoke('css_buffer', $length), implode('', $chunks), $length);
    }

    /**
     * encode a value in chunks, return their length: the binary format of the bindings (rust-css-parser,
     * src/bindings/value.rs), the conversions of the extension (to_val() of src/src/runtime.rs)
     *
     * @param list<string> $chunks
     */
    private function encode(mixed $value, array &$chunks): int
    {
        if (is_string($value)) {
            // a string that is not utf-8: bytes
            $chunks[] = (preg_match('//u', $value) ? "\x05" : "\x06") . pack('V', strlen($value));
            $chunks[] = $value;

            return 5 + strlen($value);
        }

        if (is_array($value)) {
            $list = array_is_list($value);
            $chunks[] = ($list ? "\x07" : "\x08") . pack('V', count($value));
            $length = 5;

            foreach ($value as $key => $item) {
                if (!$list) {
                    $key = (string) $key;
                    $chunks[] = pack('V', strlen($key)) . $key;
                    $length += 4 + strlen($key);
                }

                $length += $this->encode($item, $chunks);
            }

            return $length;
        }

        if (is_object($value)) {
            if ($value instanceof Undefined) {
                $chunks[] = "\x00";

                return 1;
            }

            if ($value instanceof AstArena) {
                $chunks[] = "\x0a" . pack('V', $this->handle($value));

                return 5;
            }

            if ($value instanceof AstArenaNode) {
                $chunks[] = "\x0b" . pack('VV', $this->handle($value->getArena()), $value->getId());

                return 9;
            }

            if ($value instanceof SourceMap) {
                return $this->encode($value->toJson(), $chunks);
            }

            if ($value instanceof Closure || is_callable($value)) {
                // a callback: an id, kept until the end of the call
                $object = spl_object_id($value);
                $id = $this->callbackIds[$object] ??= count($this->callbacks) + 1;
                $this->callbacks[$id] = $value;
                $name = $this->callbackNames[$object] ?? '';
                $chunks[] = "\x09" . pack('VV', $id, strlen($name)) . $name;

                return 9 + strlen($name);
            }

            return $this->encode(match (true) {
                $value instanceof JsonSerializable => $value->jsonSerialize(),
                // a generator, an ArrayObject, ...: its values
                $value instanceof Traversable => iterator_to_array($value, !$value instanceof Generator),
                // the public properties
                default => get_object_vars($value),
            }, $chunks);
        }

        $chunks[] = match (true) {
            $value === null => "\x01",
            $value === false => "\x02",
            $value === true => "\x03",
            is_int($value), is_float($value) => "\x04" . pack('e', (float) $value),
            default => "\x00",
        };

        return strlen(end($chunks));
    }

    /** the value of the exchange buffer */
    private function response(int $length): mixed
    {
        // the address of the buffer is read again after a call: the memory may have grown
        $response = $this->invoke('css_buffer', $length);
        $position = 0;

        return $this->decode(FFI::string($this->data() + $response, $length), $position);
    }

    /** decode a value of a response: the conversions of the extension (to_zval() of src/src/runtime.rs) */
    private function decode(string $data, int &$position): mixed
    {
        switch (ord($data[$position++])) {
            case 0:
            case 1:
                return null;
            case 2:
                return false;
            case 3:
                return true;
            case 4:
                $number = unpack('e', $data, $position)[1];
                $position += 8;

                // an integral number is an int, but -0
                return floor($number) === $number && abs($number) < 9007199254740992 && !($number === 0.0 && fdiv(1, $number) < 0) ? (int) $number : $number;
            case 5:
            case 6:
                return self::text($data, $position);
            case 7:
                $result = [];

                for ($count = self::u32($data, $position); $count > 0; $count--) {
                    $item = $this->decode($data, $position);
                    $result[] = $item instanceof ErrorValue ? $item->message : $item;
                }

                return $result;
            case 8:
                $result = [];

                for ($count = self::u32($data, $position); $count > 0; $count--) {
                    $key = self::text($data, $position);
                    $item = $this->decode($data, $position);
                    $result[$key] = $item instanceof ErrorValue ? $item->message : $item;
                }

                return $result;
            case 9:
                $id = self::u32($data, $position);
                self::text($data, $position);

                return $this->callbacks[$id] ?? null;
            case 10:
                return $this->arena(self::u32($data, $position));
            case 11:
                $arena = $this->arena(self::u32($data, $position));

                return new AstArenaNode($arena, self::u32($data, $position));
            case 12:
                // a promise: the PHP callbacks are synchronous
                $position += 4;

                return null;
            case 13:
                return new ErrorValue(self::text($data, $position));
            case 14:
                // a buffer of the module (the rendered code): copied once, then released
                $id = self::u32($data, $position);
                $length = self::u32($data, $position);
                $this->invoke('css_output_take', $id);
                $output = $this->invoke('css_output_ptr');
                $value = FFI::string($this->data() + $output, $length);
                $this->invoke('css_output_free');

                return $value;
            case 15:
                // a plain node (toPlainObject()): its type, then its keys (indexes) and their values
                $result = ['typ' => ord($data[$position++])];

                for ($count = ord($data[$position++]); $count > 0; $count--) {
                    $key = $this->plainKeys[ord($data[$position++])];
                    $result[$key] = $this->decode($data, $position);
                }

                return $result;
            case 16:
                return self::u32($data, $position);
            case 17:
                return ['sta' => self::u32($data, $position), 'end' => self::u32($data, $position), 'srcId' => self::u32($data, $position)];
        }

        throw new CssException('invalid value tag ' . ord($data[$position - 1]));
    }

    private static function u32(string $data, int &$position): int
    {
        $value = unpack('V', $data, $position)[1];
        $position += 4;

        return $value;
    }

    private static function text(string $data, int &$position): string
    {
        $length = self::u32($data, $position);
        $value = substr($data, $position, $length);
        $position += $length;

        return $value;
    }

    /** call an exported function with i32 arguments, return its i32 result (or null) */
    private function invoke(string $name, int ...$args): ?int
    {
        $params = $this->params;
        $values = $this->paramInts;
        $count = 0;

        foreach ($args as $arg) {
            $params[$count]->kind = self::I32;
            $values[8 * $count++ + 2] = $arg;
        }

        $nresults = $name === 'css_output_free' || $name === 'css_init' ? 0 : 1;
        $this->epoch++;
        $this->check($this->ffi->wasmtime_func_call($this->context ?? $this->callerContext(), $this->exports[$name], $params, $count, $this->results, $nresults, $this->trapAddress), $this->trap);

        // the pointers and the lengths are unsigned
        return $nresults === 0 ? null : $this->resultInts[2] & 0xFFFFFFFF;
    }

    /** the address of the memory of the module */
    /** the context of the caller of the callback that runs: read when the callback calls the module */
    private function callerContext(): CData
    {
        return $this->context = $this->ffi->wasmtime_caller_context($this->caller);
    }

    private function data(): CData
    {
        return $this->ffi->wasmtime_memory_data($this->context ?? $this->callerContext(), FFI::addr($this->memory));
    }

    private function define(CData $linker, string $name, array $params, array $results, Closure $callback): void
    {
        $ffi = $this->ffi;
        $types = function (array $kinds) use ($ffi): CData {
            $vec = $ffi->new('wasm_valtype_vec_t');

            if ($kinds === []) {
                $ffi->wasm_valtype_vec_new_empty(FFI::addr($vec));
            } else {
                $data = $ffi->new('wasm_valtype_t*[' . count($kinds) . ']');

                foreach ($kinds as $i => $kind) {
                    $data[$i] = $ffi->wasm_valtype_new($kind);
                }

                $ffi->wasm_valtype_vec_new(FFI::addr($vec), count($kinds), $data);
            }

            return $vec;
        };

        $paramTypes = $types($params);
        $resultTypes = $types($results);
        $type = $ffi->wasm_functype_new(FFI::addr($paramTypes), FFI::addr($resultTypes));
        $this->imports[] = $callback;
        $this->check($ffi->wasmtime_linker_define_func($linker, 'env', 3, $name, strlen($name), $type, $callback, null, null));
    }

    private function check(?CData $error, ?CData $trap = null): void
    {
        if ($error === null && ($trap === null || FFI::isNull($trap))) {
            return;
        }

        $message = $this->ffi->new('wasm_byte_vec_t');

        if ($error !== null) {
            $this->ffi->wasmtime_error_message($error, FFI::addr($message));
            $this->ffi->wasmtime_error_delete($error);
        } else {
            $this->ffi->wasm_trap_message($trap, FFI::addr($message));
            $this->ffi->wasm_trap_delete($trap);
        }

        // the trap of the calls is used again
        FFI::memset($this->trapAddress, 0, FFI::sizeof($this->trap));

        $text = FFI::string($message->data, $message->size);
        $this->ffi->wasm_byte_vec_delete(FFI::addr($message));

        throw new RuntimeException('css-wasm: ' . ($error === null ? $this->trapMessage($text) : $text));
    }

    /**
     * the message of a trap: the memory is full (the linear memory is limited to 4 GB), or the message of the panic that
     * stopped the module, the message of wasmtime otherwise
     */
    private function trapMessage(string $text): string
    {
        // the memory from which a trap is reported as a lack of memory
        $full = 3.5 * 2 ** 30;

        if (!isset($this->memory) || $this->trapping) {
            return $text;
        }

        $this->trapping = true;

        try {
            $context = $this->context ?? $this->callerContext();

            if ($this->ffi->wasmtime_memory_data_size($context, FFI::addr($this->memory)) >= $full) {
                return 'the WebAssembly memory is full: release the arenas that are no longer used (unset() the results)';
            }

            if (!isset($this->exports['css_panic_ptr'], $this->exports['css_panic_len'])) {
                return $text;
            }

            $length = $this->invoke('css_panic_len');
            $panic = $length === 0 ? '' : FFI::string($this->data() + $this->invoke('css_panic_ptr'), $length);

            return 'internal error: ' . ($panic === '' ? $text : $panic);
        } catch (\Throwable) {
            return $text;
        } finally {
            $this->trapping = false;
        }
    }
}
