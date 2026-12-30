<?php

declare(strict_types=1);

/*
 * The child of SequenceSweepTest: runs the cases of one sweep from a position on, but those named
 * in <dir>/skip, logging `BEGIN <position> <key>` before and `END` after each to <dir>/log, so the
 * parent knows which case ended or hung the process and where the next child resumes. `CHECK <class>`
 * and `PROBLEM <text>` lines come before the first case on each WebKit class.
 *
 *   php -dextension=gtk4.so sequence-sweep.php <relation|sequence|nesting> <dir> <from>
 */

use PhpGtk4\Tests\GtkInstances;
use PhpGtk4\Tests\SequenceSweepTest;

require __DIR__ . '/../../vendor/autoload.php';

if (!Gtk4\Gtk::init()) {
    exit(77);
}
// GTK's complaints are RobustnessTest's to gate; here only the process surviving counts
set_error_handler(static fn(): bool => true);

[$sweep, $dir, $from] = [$argv[1] ?? '', $argv[2] ?? '', (int) ($argv[3] ?? 0)];
$skip = array_flip(file("$dir/skip", FILE_IGNORE_NEW_LINES) ?: []);
$log = fopen("$dir/log", 'a');
if ($log === false) {
    exit(2);
}
// Before the first case on each WebKit class, a CHECK line and a check that there is an instance
// to call, or a reason in GtkInstances why not (GtkInstances::excused()). What a page loads is
// captured in the first such check that needs it, once, so a load that hangs is one hang with that
// CHECK as the last line, not one in every case on its objects. Each thing that went wrong is a
// PROBLEM line for the parent: here a case would only meet null and pass. The parent also holds
// every WebKit class whose cases ran to its CHECK, so a check that never runs cannot go unseen.
$checked = [];
$reported = 0;
$report = static function () use ($log, &$reported): void {
    $problems = GtkInstances::captureProblems();
    foreach (array_slice($problems, $reported) as $problem) {
        fwrite($log, 'PROBLEM ' . strtr($problem, "\n", ' ') . "\n");
    }
    $reported = count($problems);
    fflush($log);
};
$check = static function (string $class) use ($log, &$checked, $report): void {
    if (isset($checked[$class]) || !str_starts_with($class, 'Gtk4\\WebKit') || !class_exists($class)) {
        return;
    }
    $checked[$class] = true;
    fwrite($log, "CHECK $class\n");
    fflush($log);
    if (GtkInstances::make($class) === null && !GtkInstances::excused($class)) {
        fwrite($log, "PROBLEM no instance of $class, and GtkInstances does not excuse it\n");
    }
    $report();
};
foreach (SequenceSweepTest::cases($sweep) as $i => [$key, $run]) {
    if ($i < $from || isset($skip[$key])) {
        continue;
    }
    $check(substr($key, 0, (int) strpos($key, '::')));
    fwrite($log, "BEGIN $i $key\n");
    fflush($log);
    $run();
    GtkInstances::release();
    gc_collect_cycles();
    // what the case left for the loop (a queued resize, an idle) runs inside the case too
    for ($n = 0; $n < 20 && Gtk4\GLib::main_context_iteration(false); $n++) {
        gc_collect_cycles();
    }
    // and what the X server answers: an X error GDK ends the process over arrives asynchronously
    Gtk4\GdkDisplay::get_default()?->sync();
    fwrite($log, "END\n");
    fflush($log);
}
fwrite($log, "DONE\n");
