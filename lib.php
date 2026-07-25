<?php
/*
lib_id: djebel-core-lib-serve-download
lib_name: Djebel Core Serve Download
version: 1.0.0
description: SERVER-SIDE: hands a local file to the browser as a download — resumable byte ranges, traversal-safe resolution, streaming fallbacks. Does not fetch remote files. Lazily loaded, shared by any plugin that serves a file.
min_php_ver: 5.6
*/

// Not a plugin — it registers no hooks. It DOES apply filters (mime type, headers) so a consumer
// can adjust the response without this lib coupling to them. Instance-based so it's mockable.
// A pre-defined / custom implementation wins: if the class already exists, don't redeclare.
if (class_exists('Dj_App_Core_Lib_Serve_Download')) {
    return;
}

class Dj_App_Core_Lib_Serve_Download
{
    // 1MB — artifacts run to hundreds of MB; smaller chunks only add syscalls and flushes.
    const STREAM_CHUNK_SIZE = 1048576;

    // Seconds. A slow client on a large file needs far more than the usual 30.
    const TIME_LIMIT = 3600;

    const DEFAULT_MIME_TYPE = 'application/octet-stream';

    private $mime_types = [
        'zip' => 'application/zip',
        'gz' => 'application/gzip',
        'tgz' => 'application/gzip',
        'tar' => 'application/x-tar',
        'bz2' => 'application/x-bzip2',
        'xz' => 'application/x-xz',
        '7z' => 'application/x-7z-compressed',
        'dmg' => 'application/x-apple-diskimage',
        'pkg' => 'application/octet-stream',
        'exe' => 'application/vnd.microsoft.portable-executable',
        'msi' => 'application/x-msi',
        'deb' => 'application/vnd.debian.binary-package',
        'rpm' => 'application/x-rpm',
        'appimage' => 'application/octet-stream',
        'apk' => 'application/vnd.android.package-archive',
        'phar' => 'application/octet-stream',
        'pdf' => 'application/pdf',
        'csv' => 'text/csv',
        'txt' => 'text/plain',
        'json' => 'application/json',
        'xml' => 'application/xml',
    ];

    /**
     * Resolves a caller-supplied relative file against a base dir, refusing anything that
     * escapes it.
     *
     * Each segment must survive sanitizing unchanged; any difference means the caller sent
     * something it shouldn't have ('..', a stray slash, a null byte). The realpath prefix
     * check then also catches a symlink inside the base dir that points outside it.
     * @param array $params base_dir, rel_file, allowed_chars, allowed_extensions
     * @return Dj_App_Result ->file holds the absolute file on success
     */
    public function resolveFileInDir($params = [])
    {
        $res_obj = new Dj_App_Result();
        $res_obj->file = '';

        $base_dir = empty($params['base_dir']) ? '' : $params['base_dir'];

        if (empty($base_dir)) {
            $res_obj->msg = 'No base dir';

            return $res_obj;
        }

        $rel_file = empty($params['rel_file']) ? '' : $params['rel_file'];

        if (empty($rel_file)) {
            $res_obj->msg = 'No file';

            return $res_obj;
        }

        $allowed_chars = empty($params['allowed_chars']) ? [ '.', '-', '_', ] : $params['allowed_chars'];
        $segments = explode('/', $rel_file);
        $clean_segments = [];

        foreach ($segments as $segment) {
            $clean_segment = Dj_App_String_Util::sanitizeAlphaNumericExt($segment, $allowed_chars);

            if (empty($clean_segment) || $clean_segment != $segment) {
                $res_obj->msg = 'Rejected path segment';

                return $res_obj;
            }

            $clean_segments[] = $clean_segment;
        }

        $allowed_extensions = empty($params['allowed_extensions']) ? [] : $params['allowed_extensions'];

        if (!empty($allowed_extensions)) {
            $file_name = end($clean_segments);
            $ext = pathinfo($file_name, PATHINFO_EXTENSION);
            $ext = strtolower($ext);

            if (!in_array($ext, $allowed_extensions)) {
                $res_obj->msg = 'Extension not allowed';

                return $res_obj;
            }
        }

        $clean_rel_file = implode('/', $clean_segments);
        $full_file = $base_dir . '/' . $clean_rel_file;
        $real_file = realpath($full_file);
        $real_base_dir = realpath($base_dir);

        if (empty($real_base_dir) || empty($real_file)) {
            $res_obj->msg = 'File not found';

            return $res_obj;
        }

        if (strpos($real_file, $real_base_dir) !== 0) {
            $res_obj->msg = 'File outside base dir';

            return $res_obj;
        }

        if (!is_file($real_file)) {
            $res_obj->msg = 'Not a file';

            return $res_obj;
        }

        $res_obj->file = $real_file;
        $res_obj->status(true);

        return $res_obj;
    }

    /**
     * Streams a file to the browser as a download.
     *
     * Sends nothing at all when the file is unreadable, so a caller can still choose its own
     * 404 response after an error result.
     * @param string $file
     * @param array $params name (download filename override), buffer (serve this instead of
     *        reading $file), mime_type, cache_control (full Cache-Control value; overrides
     *        the HTTPS/HTTP default), exit (exit after sending)
     * @return Dj_App_Result
     * @throws Dj_App_Exception
     */
    public function serveFile($file, $params = [])
    {
        $res_obj = new Dj_App_Result();
        $buffer = empty($params['buffer']) ? '' : $params['buffer'];

        if (empty($buffer)) {
            if (empty($file) || !is_file($file) || !is_readable($file)) {
                $res_obj->msg = 'File not readable';

                return $res_obj;
            }

            $file_size = filesize($file);
        } else {
            $file_size = strlen($buffer);
        }

        // PRE hooks — nothing has been written to the response yet.
        $ctx = [
            'file' => $file,
            'file_size' => $file_size,
        ];

        $params = Dj_App_Hooks::applyFilter('app.core.lib.serve_download.filter.serve_params', $params, $ctx);

        $ctx['params'] = $params;
        Dj_App_Hooks::doAction('app.core.lib.serve_download.action.pre_serve', $ctx);

        $download_file_name = empty($params['name']) ? '' : $params['name'];

        if (empty($download_file_name)) {
            $download_file_name = basename($file);
        }

        $download_file_name = basename($download_file_name);

        if (empty($download_file_name)) {
            $res_obj->msg = 'No download file name';

            return $res_obj;
        }

        @set_time_limit(self::TIME_LIMIT);

        if (ini_get('zlib.output_compression')) {
            @ini_set('zlib.output_compression', 0);

            if (function_exists('apache_setenv')) {
                @apache_setenv('no-gzip', 1);
            }
        }

        $cache_control = empty($params['cache_control']) ? '' : $params['cache_control'];

        // A caller-chosen policy wins outright — a versioned artifact URL may be
        // immutable while a "latest" alias must never be cached.
        if (!empty($cache_control)) {
            header('Cache-Control: ' . $cache_control);
        } elseif ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off')
            || (!empty($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
        ) {
            header('Cache-Control: private, max-age=3600');
            header('Pragma: private');
        } else {
            header('Pragma: public');
        }

        // --- Conditional requests: ETag / Last-Modified -> 304 --------------------
        // A weak validator built from mtime + size (or a caller-supplied ETag, e.g. a
        // content hash) lets a client that already holds the current bytes revalidate
        // cheaply. A match short-circuits to 304 HERE — before any body and before the
        // file_served action — so a revalidation is never miscounted as a fresh download.
        $etag = empty($params['etag']) ? '' : $params['etag'];
        $last_modified = 0;

        // A real file has an mtime + size for a default validator; an in-memory buffer
        // has neither a path nor an mtime, so only an explicit ETag applies there.
        if (empty($buffer) && is_file($file)) {
            $last_modified = filemtime($file);

            if (empty($etag)) {
                $etag = 'W/"' . $last_modified . '-' . $file_size . '"';
            }
        }

        if (!empty($etag)) {
            header('ETag: ' . $etag);
        }

        if (!empty($last_modified)) {
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $last_modified) . ' GMT');
        }

        $is_not_modified = false;
        $if_none_match = empty($_SERVER['HTTP_IF_NONE_MATCH']) ? '' : $_SERVER['HTTP_IF_NONE_MATCH'];

        if (!empty($if_none_match)) {
            // If-None-Match present -> it alone decides (RFC 7232); If-Modified-Since ignored.
            $is_not_modified = !empty($etag) && $this->etagMatches($if_none_match, $etag);
        } else {
            $if_modified_since = empty($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? '' : $_SERVER['HTTP_IF_MODIFIED_SINCE'];

            if (!empty($if_modified_since) && !empty($last_modified)) {
                $modified_since = strtotime($if_modified_since);
                $is_not_modified = !empty($modified_since) && $last_modified <= $modified_since;
            }
        }

        if ($is_not_modified) {
            http_response_code(304);

            $res_obj->status(true);
            $res_obj->code('app.lib.serve_download.not_modified');

            // A 304 sends no body, but the request still reached the server. Fire the
            // not_modified action — a distinct event from a completed download.
            $not_modified_ctx = [
                'file' => $file,
                'file_size' => $file_size,
                'etag' => $etag,
            ];

            Dj_App_Hooks::doAction('app.core.lib.serve_download.action.not_modified', $not_modified_ctx);

            if (!empty($params['exit'])) {
                Dj_App::exit();
            }

            return $res_obj;
        }

        $mime_type = empty($params['mime_type']) ? '' : $params['mime_type'];

        if (empty($mime_type)) {
            $mime_type = $this->getMimeType($download_file_name);
        }

        // Quotes stripped from the plain filename, percent-encoded copy for filename* (RFC 6266).
        $download_file_name_fmt = str_replace('"', '', $download_file_name);
        $download_file_name_encoded = rawurlencode($download_file_name);

        // Quote style is picked per fragment so neither kind needs escaping: the
        // single-quoted part carries the " around the name, the double-quoted part
        // carries the '' that RFC 5987 requires after the charset.
        $content_disposition = 'attachment; filename="' . $download_file_name_fmt . '"';
        $content_disposition .= "; filename*=UTF-8''" . $download_file_name_encoded;

        $content_type_header = 'Content-Type: ' . $mime_type;
        $content_disposition_header = 'Content-Disposition: ' . $content_disposition;

        header('Expires: 0');
        header('Content-Description: File Transfer');
        header($content_type_header);
        header('Content-Transfer-Encoding: binary');
        header($content_disposition_header);

        $range_params = [
            'file_size' => $file_size,
        ];

        $range = $this->parseRange($range_params);

        // A dropped connection on a large file must resume, not restart from zero.
        header('Accept-Ranges: bytes');

        // Status goes on the wire here, not through the request object's queue.
        if (!empty($range['is_unsatisfiable'])) {
            $content_range_header = 'Content-Range: bytes */' . $file_size;

            http_response_code(416);
            header($content_range_header);
            header('Content-Length: 0');

            $res_obj->msg = 'Range not satisfiable';
            $res_obj->code('app.lib.serve_download.range_not_satisfiable');

            // A complete response, not a failure to hand back — the caller's error branch
            // would answer 404 and bury the 416 just sent.
            if (!empty($params['exit'])) {
                Dj_App::exit();
            }

            return $res_obj;
        }

        if (!empty($range['is_valid'])) {
            $content_range = 'bytes ' . $range['start'] . '-' . $range['end'] . '/' . $file_size;
            $content_range_header = 'Content-Range: ' . $content_range;
            $content_length_header = 'Content-Length: ' . $range['length'];

            http_response_code(206);
            header($content_range_header);
            header($content_length_header);
        } else {
            $content_length_header = 'Content-Length: ' . $file_size;

            header($content_length_header);
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        flush();

        if (!empty($buffer)) {
            $sent_buffer = $buffer;

            if (!empty($range['is_valid'])) {
                $sent_buffer = substr($buffer, $range['start'], $range['length']);
            }

            echo $sent_buffer;
        } else {
            $this->sendFileBody($file, $range);
        }

        // POST hooks — the body is fully written; the range in the context is the
        // SAME parse this response was built from.
        $ctx = [
            'file' => $file,
            'file_size' => $file_size,
            'download_file_name' => $download_file_name,
            'mime_type' => $mime_type,
            'range' => $range,
        ];

        Dj_App_Hooks::doAction('app.core.lib.serve_download.action.file_served', $ctx);

        $res_obj->status(true);
        $res_obj = Dj_App_Hooks::applyFilter('app.core.lib.serve_download.filter.serve_result', $res_obj, $ctx);

        if (!empty($params['exit'])) {
            Dj_App::exit();
        }

        return $res_obj;
    }

    /**
     * Writes the file body, whole or ranged.
     * @param string $file
     * @param array $range
     * @return bool
     * @throws Dj_App_Exception
     */
    private function sendFileBody($file, $range)
    {
        // A partial response has to seek, so it always takes the chunked reader.
        if (!empty($range['is_valid'])) {
            $stream_params = [
                'file' => $file,
                'start' => $range['start'],
                'length' => $range['length'],
            ];

            $stream_res = $this->streamFileRange($stream_params);

            return $stream_res;
        }

        // Whole-file path, degrading through each tier a host may have disabled.
        if (function_exists('readfile')) {
            readfile($file);

            return true;
        }

        if (function_exists('fpassthru')) {
            $fp = fopen($file, 'rb');

            if (empty($fp)) {
                throw new Dj_App_Exception('Failed to open file');
            }

            flock($fp, LOCK_SH);
            fpassthru($fp);
            @flock($fp, LOCK_UN);
            @fclose($fp);

            return true;
        }

        $stream_params = [
            'file' => $file,
            'start' => 0,
            'length' => filesize($file),
        ];

        $stream_res = $this->streamFileRange($stream_params);

        return $stream_res;
    }

    /**
     * True when an If-None-Match header covers the current ETag. '*' matches any
     * existing representation; otherwise the header is a comma-separated list and a
     * WEAK comparison is used (the optional 'W/' prefix is ignored on both sides),
     * which is what a GET revalidation calls for.
     * @param string $header raw If-None-Match value
     * @param string $etag current ETag (e.g. W/"123-456" or "sha...")
     * @return bool
     */
    public function etagMatches($header, $etag)
    {
        $header = Dj_App_String_Util::trim($header);

        if ($header == '*') {
            return true;
        }

        $etag_bare = $this->stripWeakPrefix($etag);
        $candidates = explode(',', $header);

        foreach ($candidates as $candidate) {
            $candidate_bare = $this->stripWeakPrefix($candidate);

            if (!empty($candidate_bare) && $candidate_bare == $etag_bare) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drops a leading weak-validator 'W/' plus surrounding whitespace so that W/"x"
     * and "x" compare equal.
     * @param string $etag
     * @return string
     */
    private function stripWeakPrefix($etag)
    {
        $etag = Dj_App_String_Util::trim($etag);

        if (stripos($etag, 'W/') === 0) {
            $etag = substr($etag, 2);
            $etag = Dj_App_String_Util::trim($etag);
        }

        return $etag;
    }

    /**
     * Parses a Range request header against a known size.
     *
     * Only a single `bytes=` range is handled; a multi-range request falls through to the
     * full file, which RFC 7233 explicitly allows a server to do.
     * @param array $params file_size
     * @return array has_range, is_valid, is_unsatisfiable, start, end, length
     */
    public function parseRange($params = [])
    {
        $file_size = empty($params['file_size']) ? 0 : $params['file_size'];

        $range = [
            'has_range' => false,
            'is_valid' => false,
            'is_unsatisfiable' => false,
            'start' => 0,
            'end' => 0,
            'length' => $file_size,
        ];

        if (empty($file_size)) {
            return $range;
        }

        $range['end'] = $file_size - 1;
        $header = empty($_SERVER['HTTP_RANGE']) ? '' : $_SERVER['HTTP_RANGE'];

        if (empty($header)) {
            return $range;
        }

        $range['has_range'] = true;

        // `bytes=<digits>-<digits>` with either side optional; anything else is left to the
        // full-file response.
        if (!preg_match('#^bytes=(\d*)-(\d*)$#i', $header, $matches)) {
            return $range;
        }

        $start_str = $matches[1];
        $end_str = $matches[2];

        // strlen(), NOT empty(): empty('0') is TRUE in PHP, so `bytes=0-99` would look like an
        // absent start and get served as a suffix range — the wrong bytes, for the single most
        // common resume request there is.
        $start_len = strlen($start_str);
        $end_len = strlen($end_str);

        if (empty($start_len) && empty($end_len)) {
            return $range;
        }

        if (empty($start_len)) {
            // Suffix form: `bytes=-500` means the LAST 500 bytes, not "up to 500".
            $suffix_len = (int) $end_str;

            if ($suffix_len <= 0) {
                return $range;
            }

            if ($suffix_len > $file_size) {
                $suffix_len = $file_size;
            }

            $start = $file_size - $suffix_len;
            $end = $file_size - 1;
        } else {
            $start = (int) $start_str;

            if (empty($end_len)) {
                $end = $file_size - 1;
            } else {
                $end = (int) $end_str;
            }

            if ($end > $file_size - 1) {
                $end = $file_size - 1;
            }
        }

        if ($start > $end || $start >= $file_size) {
            $range['is_unsatisfiable'] = true;

            return $range;
        }

        $range['is_valid'] = true;
        $range['start'] = $start;
        $range['end'] = $end;
        $range['length'] = $end - $start + 1;

        return $range;
    }

    /**
     * Streams a byte span with an explicit seek and bounded chunked reads.
     * @param array $params file, start, length
     * @return bool
     * @throws Dj_App_Exception
     */
    private function streamFileRange($params = [])
    {
        $file = empty($params['file']) ? '' : $params['file'];

        if (empty($file)) {
            return false;
        }

        $start = empty($params['start']) ? 0 : $params['start'];
        $bytes_left = empty($params['length']) ? 0 : $params['length'];

        if ($bytes_left <= 0) {
            return false;
        }

        $fp = fopen($file, 'rb');

        if (empty($fp)) {
            throw new Dj_App_Exception('Failed to open file');
        }

        flock($fp, LOCK_SH);

        if (!empty($start)) {
            fseek($fp, $start);
        }

        while ($bytes_left > 0 && !feof($fp) && connection_status() == CONNECTION_NORMAL) {
            $read_size = self::STREAM_CHUNK_SIZE;

            if ($bytes_left < $read_size) {
                $read_size = $bytes_left;
            }

            $buff = fread($fp, $read_size);

            if ($buff === false) {
                break;
            }

            $buff_len = strlen($buff);

            if (empty($buff_len)) {
                break;
            }

            echo $buff;
            $bytes_left -= $buff_len;

            if (ob_get_level()) {
                ob_flush();
            }

            flush();
        }

        @flock($fp, LOCK_UN);
        @fclose($fp);

        return true;
    }

    /**
     * @param string $file_name
     * @return string
     */
    public function getMimeType($file_name)
    {
        $ext = pathinfo($file_name, PATHINFO_EXTENSION);
        $ext = strtolower($ext);

        $mime_type = empty($this->mime_types[$ext]) ? self::DEFAULT_MIME_TYPE : $this->mime_types[$ext];

        $ctx = [
            'file_name' => $file_name,
            'ext' => $ext,
        ];

        $mime_type = Dj_App_Hooks::applyFilter('app.core.lib.serve_download.filter.mime_type', $mime_type, $ctx);

        return $mime_type;
    }

    public static function getInstance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new static();
        }

        return $instance;
    }
}
