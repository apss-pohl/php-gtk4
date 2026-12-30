<?php

declare(strict_types=1);

namespace PhpGtk4\Tests;

use Gtk4\GError;
use Gtk4\WebKitDownload;
use Gtk4\WebKitNetworkSession;
use Gtk4\WebKitWebView;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * A download that is over - done, failed or cancelled - refuses cancel(): WebKit (found on 2.54)
 * takes one and ends the process with SIGSEGV in a later main loop iteration (SequenceSweepTest's
 * `WebKitDownload::cancel#twice` found it). Each test runs the loop for half a second after the
 * refused call, where the crash would come.
 *
 * An ephemeral session, so nothing here touches a real profile. Skipped as a whole in a build
 * without WebKit ({@see Features}).
 */
final class WebKitDownloadTest extends GtkTestCase
{
    private const string REFUSED = 'cancel(): the download is over already';

    protected function setUp(): void
    {
        parent::setUp();
        Features::requires('webkit');
    }

    public function testACancelledDownloadRefusesASecondCancel(): void
    {
        $download = new WebKitWebView(WebKitNetworkSession::new_ephemeral())->download_uri('about:blank');
        $download->cancel();

        self::assertRefusesCancel($download);
    }

    public function testAFinishedDownloadRefusesCancel(): void
    {
        $directory = self::directory();
        try {
            $view = new WebKitWebView(WebKitNetworkSession::new_ephemeral());   // kept: a download needs its view
            $download = $view->download_uri('data:text/plain,done');
            $download->connect('decide-destination', static function (WebKitDownload $d) use ($directory): bool {
                $d->set_destination("$directory/done.txt");
                return true;
            });
            $error = null;
            $download->connect('failed', static function (WebKitDownload $d, GError $e) use (&$error): void {
                $error = $e->getMessage();
            });
            self::awaitFinished($download);
            self::assertNull($error, 'the download failed');
            self::assertStringEqualsFile("$directory/done.txt", 'done');

            self::assertRefusesCancel($download);
        } finally {
            array_map(unlink(...), glob("$directory/*") ?: []);
            rmdir($directory);
        }
    }

    /** ::failed comes before ::finished: a cancel() in its handler is refused as well. */
    public function testAFailedDownloadRefusesCancelInItsFailedHandler(): void
    {
        $directory = self::directory();
        try {
            $view = new WebKitWebView(WebKitNetworkSession::new_ephemeral());
            $download = $view->download_uri('data:text/plain,lost');
            $download->connect('decide-destination', static function (WebKitDownload $d) use ($directory): bool {
                $d->set_destination("$directory/missing/lost.txt");   // a directory that is not there
                return true;
            });
            $refused = null;
            $download->connect('failed', static function (WebKitDownload $d) use (&$refused): void {
                try {
                    $d->cancel();
                    $refused = 'taken';
                } catch (\LogicException $e) {
                    $refused = $e->getMessage();
                }
            });
            self::awaitFinished($download);
            self::assertSame(self::REFUSED, $refused, 'cancel() in the ::failed handler');

            self::assertRefusesCancel($download);
        } finally {
            rmdir($directory);
        }
    }

    /**
     * What marks a download as over is WebKit's to emit: from PHP, a download still running would
     * refuse cancel() afterwards. Both are refused, and cancel() still reaches the running download.
     */
    #[TestWith(['finished', false])]
    #[TestWith(['failed', true])]
    public function testPhpCannotEmitTheEndOfARunningDownload(string $signal, bool $withError): void
    {
        $view = new WebKitWebView(WebKitNetworkSession::new_ephemeral());   // kept: a download needs its view
        $download = $view->download_uri('about:blank');
        try {
            $download->emit($signal, ...($withError ? [new GError('emitted', 0)] : []));
            self::fail("emit('$signal') on a running download was taken");
        } catch (\LogicException $e) {
            self::assertStringContainsString("WebKitDownload::$signal is run by WebKit", $e->getMessage());
        }

        $download->cancel();   // not refused: the download was not over
        self::assertRefusesCancel($download);
    }

    /** A fresh private directory for a download's destination. */
    private static function directory(): string
    {
        $directory = sys_get_temp_dir() . '/php-gtk4-download-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0o700));
        return $directory;
    }

    private static function awaitFinished(WebKitDownload $download): void
    {
        $finished = false;
        $download->connect('finished', static function () use (&$finished): void {
            $finished = true;
        });
        self::assertTrue(self::pumpUntil(static function () use (&$finished): bool {
            return $finished;
        }), 'the download did not finish');
    }

    private static function assertRefusesCancel(WebKitDownload $download): void
    {
        try {
            $download->cancel();
            self::fail('cancel() on a download that is over was taken');
        } catch (\LogicException $e) {
            self::assertSame(self::REFUSED, $e->getMessage());
        }
        self::pumpFor(0.5);
    }
}
