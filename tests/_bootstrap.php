<?php
/**
 * Shared scaffolding for the Bot Triage harnesses.
 *
 * check() with its argument order enforced, Zen Cart's notifier (attach/notify really call the
 * observers), a fake database that records every statement and answers by substring, and the two
 * messageStack signatures. Nothing here needs a web server or a database.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

function bt_plugin_dir()
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $found = [];
    foreach (glob(dirname(__DIR__) . '/zc_plugins/BotTriage/v*', GLOB_ONLYDIR) as $candidate) {
        if (is_file($candidate . '/manifest.php')) {
            $found[] = str_replace('\\', '/', $candidate);
        }
    }
    if ($found === []) {
        fwrite(STDERR, "cannot locate the plugin directory\n");
        exit(2);
    }
    usort($found, static function ($a, $b) {
        return version_compare(basename($a), basename($b));
    });
    return $dir = end($found);
}

function bt_repo_root()
{
    return dirname(bt_plugin_dir(), 3);
}

$GLOBALS['bt_failures'] = 0;

function check($label, $cond)
{
    if (!is_string($label) || is_string($cond)) {
        fwrite(STDERR, "\n  ABORT check() takes (label, condition) -- arguments look reversed\n");
        exit(2);
    }
    if ($cond) {
        echo "  ok    $label\n";
    } else {
        $GLOBALS['bt_failures']++;
        echo "  FAIL  $label\n";
    }
}

function section($title)
{
    echo "\n[$title]\n";
}

function bt_done($summary)
{
    echo "\n";
    if ($GLOBALS['bt_failures'] > 0) {
        echo "FAIL: {$GLOBALS['bt_failures']} check(s) failed -- $summary\n";
        exit(1);
    }
    echo "PASS: $summary\n";
    exit(0);
}

/**
 * Run a PHP snippet in a child process and return its output. Settings are constants, which
 * can't be redefined, so a scenario with other settings runs on its own. A temp script, because
 * escapeshellarg() strips double quotes on Windows.
 */
function bt_child($code)
{
    $script = tempnam(sys_get_temp_dir(), 'bt');
    file_put_contents($script, "<?php\n" . $code);
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL ' . escapeshellarg($script) . ' 2>&1');
    unlink($script);
    return $out;
}

/** Run this harness again in a child process with an argument, and fold its result into ours. */
function bt_run_self($file, $arg)
{
    $out = [];
    $status = 1;
    exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL ' . escapeshellarg($file) . ' ' . escapeshellarg($arg) . ' 2>&1', $out, $status);
    echo "\n" . implode("\n", $out) . "\n";
    if ($status !== 0 || !preg_match('/^PASS:/m', implode("\n", $out))) {
        $GLOBALS['bt_failures']++;
    }
}

if (!class_exists('base', false)) {
    /** Zen Cart's notifier: notify() calls each attached observer's update() by reference, as core does. */
    class base
    {
        public static $observers = [];

        public function attach(&$observer, $eventIDArray)
        {
            foreach ($eventIDArray as $eventID) {
                self::$observers[$eventID][] = $observer;
            }
        }

        public function notify($eventID, $param1 = [], &$param2 = null, &$param3 = null)
        {
            foreach (self::$observers[$eventID] ?? [] as $observer) {
                $observer->update($this, $eventID, $param1, $param2, $param3);
            }
        }
    }
}

class BtNotifier extends base
{
}

class BtResult implements IteratorAggregate
{
    public $fields = [];
    public $EOF = true;
    private $rows;

    public function __construct(array $rows = [])
    {
        $this->rows = $rows;
        $this->fields = $rows[0] ?? [];
        $this->EOF = ($rows === []);
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->rows);
    }
}

class BtDb
{
    public $log = [];
    /** substring => rows (a list of assoc arrays); the first matching needle answers */
    public $answers = [];
    public $lastId = 0;
    /** core's queryFactory: connect() leaves dieOnErrors on, and set_error() records the error */
    public $dieOnErrors = true;
    public $error_number = 0;
    public $error_text = '';
    /** substring => [errno, message]: a statement matching one fails the way core's does */
    public $failures = [];
    /** set when a statement failed while dieOnErrors was on: core would have stopped the page */
    public $died = false;

    public function Execute($sql, $limit = null, $cache = false, $cachetime = 0, $remove = false)
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql));
        $this->log[] = $sql;
        foreach ($this->failures as $needle => $error) {
            if (stripos($sql, $needle) !== false) {
                $this->error_number = $error[0];
                $this->error_text = $error[1];
                if ($this->dieOnErrors) {
                    $this->died = true;
                }
                return new BtResult([]);
            }
        }
        if (stripos($sql, 'INSERT') === 0) {
            $this->lastId++;
        }
        foreach ($this->answers as $needle => $rows) {
            if (stripos($sql, $needle) !== false) {
                return new BtResult($rows);
            }
        }
        return new BtResult([]);
    }

    public function prepare_input($s)
    {
        return addslashes((string)$s);
    }

    public function insert_ID()
    {
        return $this->lastId;
    }

    public function matching($needle)
    {
        return array_values(array_filter($this->log, static function ($s) use ($needle) {
            return stripos($s, $needle) !== false;
        }));
    }
}

class BtMessageStack
{
    public $messages = [];

    /** Storefront: add($class, $message, $type) */
    public function add($a, $b = '', $c = 'error')
    {
        $this->messages[] = ['class' => $a, 'message' => $b, 'type' => $c];
    }

    /** Admin: add_session($message, $type); storefront: add_session($class, $message, $type) */
    public function add_session($a, $b = 'error', $c = null)
    {
        $this->messages[] = $c === null ? ['class' => 'session', 'message' => $a, 'type' => $b] : ['class' => $a, 'message' => $b, 'type' => $c];
    }
}

/** Every PHP file the plugin ships, as plugin-relative path => source. */
function bt_shipped_php()
{
    $files = [];
    $plugin = bt_plugin_dir();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (strtolower($f->getExtension()) === 'php') {
            $files[substr(str_replace('\\', '/', $f->getPathname()), strlen($plugin) + 1)] = (string)file_get_contents($f->getPathname());
        }
    }
    ksort($files);
    return $files;
}
