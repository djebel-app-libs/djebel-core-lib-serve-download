<?php
/**
 * Tests for Dj_App_Core_Lib_Serve_Download's conditional-request surface: the ETag
 * matching semantics, plus the 304 path that fires action.not_modified (which drives
 * revalidation counting). Run via the lib's test bootstrap — the CORE loads every core
 * lib itself; nothing is hand-listed here.
 */

use PHPUnit\Framework\TestCase;

class Dj_App_Core_Lib_Serve_Download_Test extends TestCase
{
    private $serve_obj;

    private static $not_modified_ctx = null;

    protected function setUp(): void
    {
        $this->serve_obj = Dj_App_Core_Lib_Serve_Download::getInstance();
    }

    // ---- etagMatches(): If-None-Match semantics ----

    public function testEtagStarMatchesAny()
    {
        $matches = $this->serve_obj->etagMatches('*', '"abc"');

        $this->assertTrue($matches);
    }

    public function testEtagExactMatch()
    {
        $matches = $this->serve_obj->etagMatches('"abc"', '"abc"');

        $this->assertTrue($matches);
    }

    public function testEtagWeakPrefixComparesEqual()
    {
        // A GET revalidation is a WEAK comparison: W/"abc" and "abc" are the same entity.
        $matches = $this->serve_obj->etagMatches('W/"abc"', '"abc"');

        $this->assertTrue($matches);
    }

    public function testEtagMatchesAnyMemberOfAList()
    {
        $matches = $this->serve_obj->etagMatches('"nope", "abc"', '"abc"');

        $this->assertTrue($matches);
    }

    public function testEtagRejectsDifferentValue()
    {
        $matches = $this->serve_obj->etagMatches('"nope"', '"abc"');

        $this->assertFalse($matches);
    }

    public function testEtagEmptyHeaderNeverMatches()
    {
        $matches = $this->serve_obj->etagMatches('', '"abc"');

        $this->assertFalse($matches);
    }

    // ---- serveFile(): the 304 path ----

    public static function captureNotModified($ctx = [], $event = '')
    {
        self::$not_modified_ctx = $ctx;
    }

    public function testServeFileAnswers304AndFiresNotModifiedOnMatchingEtag()
    {
        self::$not_modified_ctx = null;

        $tmp_file = tempnam(sys_get_temp_dir(), 'dj_serve_test_');
        $write_res = file_put_contents($tmp_file, 'oterm-test-payload');
        $this->assertNotFalse($write_res, 'Failed to write the serve-file fixture');

        $etag = '"content-hash-xyz"';

        Dj_App_Hooks::addAction('app.core.lib.serve_download.action.not_modified', ['Dj_App_Core_Lib_Serve_Download_Test', 'captureNotModified']);

        // $_SERVER is process-global; capture + restore so the mutation never leaks.
        $had_inm = isset($_SERVER['HTTP_IF_NONE_MATCH']);
        $saved_inm = $had_inm ? $_SERVER['HTTP_IF_NONE_MATCH'] : '';

        try {
            $_SERVER['HTTP_IF_NONE_MATCH'] = $etag;

            $serve_params = [
                'etag' => $etag,
            ];

            // The 304 branch returns BEFORE serveFile clears output buffers, so this
            // ob_start survives to prove no body was written.
            ob_start();
            $serve_res = $this->serve_obj->serveFile($tmp_file, $serve_params);
            $body = ob_get_clean();

            $this->assertTrue($serve_res->isSuccess());
            $this->assertStringContainsString('not_modified', $serve_res->code());
            $this->assertEmpty($body, 'A 304 sends no body');
            $this->assertNotNull(self::$not_modified_ctx, 'The not_modified action must fire so a revalidation is counted');
            $this->assertSame($tmp_file, self::$not_modified_ctx['file']);
        } finally {
            Dj_App_Hooks::removeAction('app.core.lib.serve_download.action.not_modified', ['Dj_App_Core_Lib_Serve_Download_Test', 'captureNotModified']);

            if ($had_inm) {
                $_SERVER['HTTP_IF_NONE_MATCH'] = $saved_inm;
            } else {
                unset($_SERVER['HTTP_IF_NONE_MATCH']);
            }

            http_response_code(200);
            unlink($tmp_file);
            self::$not_modified_ctx = null;
        }
    }
}
