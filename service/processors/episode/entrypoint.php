<?php
// The manager is short-lived and reloads processors each pass. A detached child
// holds the lock until it finishes; only a started run advances the wall clock.
$GLOBALS['TASKS']['episode'] = [];
$GLOBALS['TASKS']['episode']['fn'] = function () {
    $lock = @fopen('/tmp/herika_episode_scheduler.lock', 'c+');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        if ($lock) fclose($lock);
        return;
    }
    rewind($lock);
    $last = (int)trim((string)stream_get_contents($lock));
    if (time() - $last < 120) {
        fclose($lock);
        return;
    }
    $pid = pcntl_fork();
    if ($pid === -1) {
        echo "[EPISODE] Could not fork episode worker\n";
        fclose($lock);
        return;
    }
    if ($pid > 0) {
        // Do not unlock: the child retains the shared open file description.
        fclose($lock);
        return;
    }
    rewind($lock);
    ftruncate($lock, 0);
    fwrite($lock, (string)time());
    fflush($lock);
    echo '[EPISODE] Starting --once at ' . gmdate('c') . "\n";
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($GLOBALS['ENGINE_ROOT'] . 'lib/episode_memory.php') . ' --once 2>&1', $status);
    echo '[EPISODE] Finished --once exit=' . $status . ' at ' . gmdate('c') . "\n";
    fclose($lock);
    exit($status);
};
