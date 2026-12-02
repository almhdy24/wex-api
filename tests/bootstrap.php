<?php

declare(strict_types=1);

/**
 * T-04/T-05: every phpunit run starts from a fresh testing database (the shared sqlite file accumulated
 * rows and DDL between runs, which made order-stock and spec-engine tests order-dependent).
 * Set KEEP_TEST_DB=1 to reuse the file while debugging.
 */
if (getenv('KEEP_TEST_DB') !== '1') {
    foreach (['test.sqlite', 'test.sqlite-wal', 'test.sqlite-shm', 'test.sqlite-journal'] as $f) {
        @unlink(dirname(__DIR__) . '/writable/database/' . $f);
    }
}

// The maintenance flag file mirrors an admin setting and survives the database reset: a test that turned
// maintenance on must never leak a 503 into the next test file.
@unlink(dirname(__DIR__) . '/writable/maintenance.flag');

require dirname(__DIR__) . '/vendor/codeigniter4/framework/system/Test/bootstrap.php';
