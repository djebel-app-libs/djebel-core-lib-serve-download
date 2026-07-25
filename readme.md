# djebel-core-lib-serve-download

**Server-side.** Hands a local file to the browser as a download: resumable byte ranges,
traversal-safe path resolution, and streaming fallbacks for hosts that disable the usual
output functions.

This does **not** fetch remote files — it only writes an HTTP response for a file already
on disk.

Class: `Dj_App_Core_Lib_Serve_Download` · lib id: `djebel-core-lib-serve-download` ·
min PHP: 5.6

## Install

Add as a submodule under the app's private lib dir:

```bash
git submodule add git@github.com:djebel-app-libs/djebel-core-lib-serve-download.git \
    .ht_djebel/app/lib/djebel-core-lib-serve-download
```

Then enable lib loading in `.ht_djebel/conf/app.ini`:

```ini
[app]
load_libs = 1
```

## Usage

Load on demand at the call site, then resolve and serve:

```php
Dj_App_Lib::loadLib('djebel-core-lib-serve-download');
$serve_obj = Dj_App_Core_Lib_Serve_Download::getInstance();

$resolve_params = [
    'base_dir' => $downloads_dir,
    'rel_file' => $rel_file,
    'allowed_extensions' => [ 'zip', ],
];

$resolve_res = $serve_obj->resolveFileInDir($resolve_params);

if ($resolve_res->isError()) {
    $req_obj->servePageNotFound();

    return false;
}

$serve_params = [
    'exit' => 1,
];

$serve_res = $serve_obj->serveFile($resolve_res->file, $serve_params);
```

Resolution and serving are separate calls on purpose — the caller decides what a rejected
path means (404, 403, a redirect), instead of that policy being baked in here.

## API

### `resolveFileInDir($params = [])`

Turns a caller-supplied relative file into an absolute one, refusing anything that escapes
the base dir.

| key | required | default | meaning |
|---|---|---|---|
| `base_dir` | yes | — | Directory the file must resolve inside. |
| `rel_file` | yes | — | Caller-supplied relative file, e.g. `stable/1.0.1/app.zip`. |
| `allowed_chars` | no | `[ '.', '-', '_', ]` | Extra chars a path segment may keep. |
| `allowed_extensions` | no | `[]` (any) | Lowercase extensions to accept. |

Answers a `Dj_App_Result`. On success `status` is true and `file` holds the absolute file;
on failure `msg` says which guard rejected it — `No base dir`, `No file`,
`Rejected path segment`, `Extension not allowed`, `File not found`, `File outside base dir`,
`Not a file`.

Two independent guards run: every path segment must survive sanitizing unchanged (so `..`,
a stray slash or a null byte is rejected), and the resolved file must still sit under the
resolved base dir (so a symlink pointing outside is rejected).

### `serveFile($file, $params = [])`

Writes the download response.

| key | required | default | meaning |
|---|---|---|---|
| `name` | no | the file's own basename | Filename shown to the browser. |
| `buffer` | no | — | Serve this string instead of reading `$file`. |
| `mime_type` | no | from the extension | Override the `Content-Type`. |
| `cache_control` | no | varies with HTTPS | Full `Cache-Control` value; overrides the default pair. |
| `etag` | no | weak `W/"<mtime>-<size>"` | ETag validator; pass a content hash for a stable one (survives file re-checkouts). |
| `exit` | no | — | End the request once the body is written. |

Answers a `Dj_App_Result`. Nothing at all is written when the file is unreadable, so a
caller can still choose its own 404 after an error.

Headers sent: `Content-Type`, `Content-Disposition` (RFC 6266, with the percent-encoded
`filename*` form), `Content-Length`, `Accept-Ranges`, `Content-Description`,
`Content-Transfer-Encoding`, `Expires`, `ETag`, `Last-Modified`, and a
`Cache-Control`/`Pragma` pair that varies with HTTPS.

### `parseRange($params = [])`

Parses the request's `Range` header against a known size. Takes `file_size`; answers an
array of `has_range`, `is_valid`, `is_unsatisfiable`, `start`, `end`, `length`.

Called for you by `serveFile()` — useful directly only when writing a response by hand.

### `etagMatches($header, $etag)`

Tests an `If-None-Match` header against an ETag using a WEAK comparison — `*` matches any
representation, the `W/` prefix is ignored on both sides, and a comma-separated list
matches on any member. Called for you by `serveFile()`; public so the conditional logic is
unit-testable.

### `getMimeType($file_name)`

Maps an extension to a `Content-Type`, or `application/octet-stream` when unknown.

Known: `zip` `gz` `tgz` `tar` `bz2` `xz` `7z` `dmg` `pkg` `exe` `msi` `deb` `rpm`
`appimage` `apk` `phar` `pdf` `csv` `txt` `json` `xml`

## Byte ranges

`Accept-Ranges: bytes` is always advertised, so an interrupted transfer of a large file
resumes rather than restarting.

| Request | Response |
|---|---|
| no `Range` | `200` + the whole file |
| `bytes=0-99` | `206` + `Content-Range: bytes 0-99/<size>` |
| `bytes=500-` | `206`, from 500 to the end |
| `bytes=-100` | `206`, the **last** 100 bytes |
| `bytes=999999-` (past the end) | `416` + `Content-Range: bytes */<size>`, code `app.lib.serve_download.range_not_satisfiable` |
| multi-range (`bytes=0-9,20-29`) | `200` + the whole file (allowed by RFC 7233) |

A 416 is a finished response: with `exit` set the request ends there, so a caller's error
branch cannot overwrite the status with its own 404.

## Conditional requests (ETag / 304)

Every response carries an `ETag` and `Last-Modified`. The default validator is built from
the file's mtime + size; pass an `etag` param to override it with a content hash (stable
across file re-checkouts). A revalidating client short-circuits to `304 Not Modified` — no
body — when its validator still matches:

| Request header | Matches? | Response |
|---|---|---|
| `If-None-Match: <etag>` | yes (`*`, exact, or a weak-compared list member) | `304`, no body, code `app.lib.serve_download.not_modified` |
| `If-Modified-Since: <http-date>` | file not modified since that date | `304`, no body |
| (either) | no | normal `200` / `206` |

`If-None-Match` takes precedence over `If-Modified-Since` (RFC 7232). The 304 is a finished
response (with `exit` set the request ends there), and it fires `action.not_modified` — NOT
`file_served` — so a listener can record a revalidation distinctly from a full download.

## Streaming

A whole-file response degrades through each tier a host may have disabled —
`readfile()`, then `fpassthru()`, then a chunked `fread()` loop. A ranged response always
takes the chunked reader, since it has to seek first.

Reads are 1 MB per chunk (`STREAM_CHUNK_SIZE`) and the time limit is raised to one
hour (`TIME_LIMIT`) so a slow client on a large file is not cut off. Output
compression and buffering are turned off before the body is written, so nothing buffers a
multi-hundred-MB file in memory.

## Filters

| Filter | Value | Context |
|---|---|---|
| `app.core.lib.serve_download.filter.serve_params` | the `serveFile()` `$params` (PRE — adjust `name`, `mime_type`, `cache_control`, `exit` before anything is sent) | `file`, `file_size` |
| `app.core.lib.serve_download.filter.mime_type` | the chosen `Content-Type` | `file_name`, `ext` |
| `app.core.lib.serve_download.filter.serve_result` | the answered `Dj_App_Result` (POST — extend/inspect after a successful send) | same as `file_served` |

## Actions

| Action | Fires | Context |
|---|---|---|
| `app.core.lib.serve_download.action.pre_serve` | before ANY header/body output | `file`, `file_size`, `params` |
| `app.core.lib.serve_download.action.file_served` | after the body is FULLY written (200/206; never on 416 or errors) | `file`, `file_size`, `download_file_name`, `mime_type`, `range` |
| `app.core.lib.serve_download.action.not_modified` | on a `304` (a conditional request matched; no body sent) | `file`, `file_size`, `etag` |

Download tracking belongs on `file_served` — the `range` context is the SAME parse the
response was built from, so a listener can skip resumed requests without re-reading the
`Range` header. To count revalidations too, listen on `not_modified` (a 304 sends no body,
but the request still reached the server).

No hooks are registered — this only applies filters and fires actions, so a consumer can
adjust or observe the response without the lib knowing about it.

## Overriding

The class is declared behind a `class_exists()` guard, so an app that defines its own
`Dj_App_Core_Lib_Serve_Download` before the lib loads keeps its version.

## License

GPL-2.0
