<?php

declare(strict_types=1);

/*
 * e2e Pest 配置与公共 helper。
 * - Unit/ 为纯单元测试（不启动 server）；Feature/ 为集成测试（真实 webman 进程 + HTTP）
 * - Feature 闭包经 pest()->extend(Tests\TestCase::class)->in('Feature') 绑定（laravel 骨架同款机制）
 * - 公共 helper 只放这里；用例只声明「等哪个 channel / 等什么内容」
 */

use Tests\TestCase;
use WebmanTech\Testing\Exceptions\WebmanTestingTimeoutException;

pest()->extend(TestCase::class)->in('Feature');

if (!function_exists('e2e_array_sort_recursive')) {
    /**
     * 递归 ksort，用于忽略 key 顺序比对两个结构化数组
     */
    function e2e_array_sort_recursive(array $array): array
    {
        ksort($array);
        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $array[$key] = e2e_array_sort_recursive($value);
            }
        }

        return $array;
    }
}

if (!function_exists('e2e_crontab_task_count')) {
    /**
     * 统计 cron 任务副作用文件的行数（每执行一次追加一行）；$runtimePath 为 server 的 runtime 目录
     */
    function e2e_crontab_task_count(string $runtimePath): int
    {
        $file = rtrim($runtimePath, '/') . '/crontab-task-e2e.log';

        return is_file($file) ? count(file($file, FILE_IGNORE_NEW_LINES)) : 0;
    }
}

if (!function_exists('e2e_log_file')) {
    /**
     * 按 channel 定位最新日志文件；不依赖测试进程时区，避免跨日错位。
     *
     * 兼容两种布局：
     * - SplitMode：logs/{channel}/{channel}-*.log
     * - 默认 RotatingFileHandler：logs/{channel}-*.log
     *
     * $patterns 可覆盖默认规则（传 glob 模式数组）。
     */
    function e2e_log_file(string $runtimePath, string $channel, ?array $patterns = null): string
    {
        $logsDir = rtrim($runtimePath, '/') . '/logs';
        $patterns ??= [
            $logsDir . '/' . $channel . '/' . $channel . '-*.log',
            $logsDir . '/' . $channel . '-*.log',
        ];

        $candidates = [];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $candidates[$file] = true;
            }
        }

        if ($candidates !== []) {
            $files = array_keys($candidates);
            usort($files, static fn(string $a, string $b): int => (filemtime($b) ?: 0) <=> (filemtime($a) ?: 0));

            return $files[0];
        }

        return $logsDir . '/' . $channel . '-' . date('Y-m-d') . '.log';
    }
}

if (!function_exists('e2e_log_matches')) {
    /**
     * 通用日志内容匹配：
     * - string：包含该子串
     * - string[]：包含全部子串
     * - Closure(string $content, string $logFile): bool：自定义判定
     */
    function e2e_log_matches(string $content, string|array|Closure $expect, string $logFile = ''): bool
    {
        if ($expect instanceof Closure) {
            return (bool)$expect($content, $logFile);
        }
        if ($content === '') {
            return false;
        }
        foreach ((array)$expect as $needle) {
            if (!str_contains($content, $needle)) {
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('e2e_log_diagnostics')) {
    /**
     * 超时诊断快照。$target 可以是日志文件，也可以是任意副作用文件。
     */
    function e2e_log_diagnostics(string $runtimePath, string $target, string $label = 'target'): string
    {
        $lines = ['--- e2e diagnostics ---'];
        $lines[] = 'now: ' . date('Y-m-d H:i:s P');
        $lines[] = 'php timezone: ' . date_default_timezone_get();
        $lines[] = "{$label}: {$target}";
        $lines[] = "{$label} exists: " . (is_file($target) ? 'yes' : 'no');
        if (is_file($target)) {
            clearstatcache(true, $target);
            $size = filesize($target);
            $mtime = filemtime($target);
            $lines[] = "{$label} size: " . ($size === false ? 'unknown' : $size)
                . ', mtime: ' . ($mtime === false ? 'unknown' : date('Y-m-d H:i:s', $mtime));
            $lines[] = "{$label} tail: " . substr((string)file_get_contents($target), -600);
        }

        $logsDir = rtrim($runtimePath, '/') . '/logs';
        if (is_dir($logsDir)) {
            $files = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($logsDir, FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f->isFile()) {
                    $files[] = $f;
                }
            }
            usort($files, fn(SplFileInfo $a, SplFileInfo $b): int => $b->getMtime() <=> $a->getMtime());
            $lines[] = 'logs dir (latest 12 of ' . count($files) . '):';
            foreach (array_slice($files, 0, 12) as $f) {
                $lines[] = '  ' . substr($f->getPathname(), strlen($runtimePath) + 1)
                    . ' (' . $f->getSize() . 'B, ' . date('Y-m-d H:i:s', $f->getMtime()) . ')';
            }
        } else {
            $lines[] = "logs dir missing: {$logsDir}";
        }

        $channelCfg = dirname($runtimePath) . '/config/plugin/webman-tech/logger/log-channel.php';
        $lines[] = 'logger channel config: ' . (is_file($channelCfg) ? 'present' : 'missing');

        $workerLog = $logsDir . '/workerman.log';
        if (is_file($workerLog)) {
            $lines[] = 'workerman.log tail:';
            $lines[] = implode("\n", array_slice((array)file($workerLog, FILE_IGNORE_NEW_LINES), -15));
        }

        return implode("\n", $lines);
    }
}

if (!function_exists('e2e_wait_for_log_content')) {
    /**
     * 等待 channel 日志出现且内容满足 $expect，返回匹配时的完整日志内容。
     * 超时抛 WebmanTestingTimeoutException，并附带通用诊断快照。
     */
    function e2e_wait_for_log_content(
        string $runtimePath,
        string $channel,
        string|array|Closure $expect,
        float $timeout = 10.0,
        float $interval = 0.2,
    ): string {
        $deadline = microtime(true) + $timeout;
        $last = '';
        $logFile = e2e_log_file($runtimePath, $channel);

        while (microtime(true) < $deadline) {
            // 每轮重新定位：worker 可能刚创建跨日新文件
            $logFile = e2e_log_file($runtimePath, $channel);
            $content = is_file($logFile) ? (string)file_get_contents($logFile) : '';
            if (e2e_log_matches($content, $expect, $logFile)) {
                return $content;
            }
            $last = $content;
            usleep((int)($interval * 1_000_000));
        }

        throw new WebmanTestingTimeoutException(sprintf(
            "等待日志内容超时(%.1fs)，channel=%s，最后内容长度=%d\n%s",
            $timeout,
            $channel,
            strlen($last),
            e2e_log_diagnostics($runtimePath, $logFile, "{$channel} log"),
        ));
    }
}

if (!function_exists('e2e_wait_for_with_diagnostics')) {
    /**
     * 通用 webmanWaitFor 包装：任意轮询超时都附加诊断快照后重抛。
     */
    function e2e_wait_for_with_diagnostics(
        Closure $wait,
        string $runtimePath,
        string $target,
        string $label = 'target',
    ): mixed {
        try {
            return $wait();
        } catch (WebmanTestingTimeoutException $e) {
            throw new WebmanTestingTimeoutException(
                $e->getMessage() . "\n" . e2e_log_diagnostics($runtimePath, $target, $label),
                0,
                $e,
            );
        }
    }
}
