<?php declare(strict_types=1);

/**
 * A function runtime that exits when Lambda shuts it down, as Bref\FunctionRuntime\Main runs one.
 *
 * It says on its output what it went through; the lines are what the test reads.
 */

use Bref\Runtime\LambdaRuntime;

require __DIR__ . '/../../../../vendor/autoload.php';

register_shutdown_function(function (): void {
    echo "shutdown function ran\n";
});

$runtime = new LambdaRuntime($_SERVER['argv'][1], 'phpunit');
$runtime->exitOnShutdown();

try {
    do {
        $handled = $runtime->processNextEvent(function (array $event): array {
            echo "handled an invocation\n";

            return ['handled' => $event];
        });
    } while ($handled);
} catch (Throwable $e) {
    echo $e->getMessage() . "\n";
    exit(3);
}
