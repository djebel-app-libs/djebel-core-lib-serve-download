<?php
/**
 * Tests the 304 path of Dj_App_Core_Lib_Serve_Download: no body, and action.not_modified
 * fires, which is what a listener counts revalidations by.
 */

use PHPUnit\Framework\TestCase;

class Dj_App_Core_Lib_Serve_Download_Test extends TestCase
{
    private $serve_obj;

    private static $not_modified_ctx = null;

    private $original_server = [];

    protected function setUp(): void
    {
        $this->original_server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->serve_obj = Dj_App_Core_Lib_Serve_Download::getInstance();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->original_server;
    }

    // ---- serveFile(): the 304 path ----

    public static function captureNotModified($ctx = [], $event = '')
    {
        self::$not_modified_ctx = $ctx;
    }

    public function testServeFileAnswers304AndFiresNotModifiedOnMatchingEtag()
    {
        self::$not_modified_ctx = null;

        $served_file = __FILE__;
        $etag = '"content-hash-xyz"';

        Dj_App_Hooks::addAction('app.core.lib.serve_download.action.not_modified', ['Dj_App_Core_Lib_Serve_Download_Test', 'captureNotModified']);

        try {
            $_SERVER['HTTP_IF_NONE_MATCH'] = $etag;

            $serve_params = [
                'etag' => $etag,
            ];

            // The 304 branch returns BEFORE serveFile clears output buffers, so this
            // ob_start survives to prove no body was written.
            ob_start();
            $serve_res = $this->serve_obj->serveFile($served_file, $serve_params);
            $body = ob_get_clean();

            $this->assertTrue($serve_res->isSuccess());
            $this->assertStringContainsString('not_modified', $serve_res->code());
            $this->assertEmpty($body, 'A 304 sends no body');
            $this->assertNotNull(self::$not_modified_ctx, 'The not_modified action must fire so a revalidation is counted');
            $this->assertSame($served_file, self::$not_modified_ctx['file']);
        } finally {
            Dj_App_Hooks::removeAction('app.core.lib.serve_download.action.not_modified', ['Dj_App_Core_Lib_Serve_Download_Test', 'captureNotModified']);

            http_response_code(200);
            self::$not_modified_ctx = null;
        }
    }
}
