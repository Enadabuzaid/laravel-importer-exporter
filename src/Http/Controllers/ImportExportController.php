<?php

namespace Enadstack\ImporterExporter\Http\Controllers;

use Enadstack\ImporterExporter\Models\IeFile;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;

/**
 * V1: thin controller that delegates to user-defined Importer/Exporter classes
 * which you register in config('importer-exporter.importers/exporters').
 *
 * Importers must expose: headers()
 * Exporters must expose: headers(), source(array $filters), map($item)
 */
class ImportExportController extends Controller
{
    /**
     * MIME types browsers and operating systems commonly report for a .csv file.
     */
    private const CSV_MIME_TYPES = [
        'text/csv',
        'text/plain',
        'text/comma-separated-values',
        'application/csv',
        'application/vnd.ms-excel',
        'application/octet-stream',
    ];

    /**
     * Byte sequence Excel and friends prepend when saving CSV as "UTF-8 with BOM".
     */
    private const UTF8_BOM = "\xEF\xBB\xBF";

    public function template(string $type)
    {
        $importer = $this->resolveImporter($type);
        abort_unless($importer, 404, "Importer for [$type] is not registered.");

        $headers = $importer->headers();
        $csv = implode(',', $headers) . PHP_EOL;

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$type}_template.csv\"",
        ]);
    }

    public function import(Request $request)
    {
        $request->validate([
            'type' => ['required','string'],
            'file' => ['required','file','mimetypes:'.implode(',', self::CSV_MIME_TYPES)],
        ]);

        $type = $request->string('type')->toString();
        abort_unless($this->resolveImporter($type), 422, "Importer for [$type] is not registered.");

        $disk = config('importer-exporter.disk');
        $upload = $request->file('file');
        $storedPath = $upload->store('ie/imports', $disk);

        $file = IeFile::create([
            'type'          => $type,
            'direction'     => 'import',
            'status'        => 'uploaded',
            'disk'          => $disk,
            'path'          => $storedPath,
            'original_name' => $upload->getClientOriginalName(),
            'mimetype'      => $upload->getClientMimeType(),
            'size'          => $upload->getSize(),
            'user_id'       => optional($request->user())->id,
        ]);

        // V1: just mark as queued; processing job comes next step
        // dispatch(new \Enadstack\ImporterExporter\Jobs\ProcessImportJob($file->id));
        //$file->update(['status' => 'queued']);
        try {
            $this->processNow($file);
        } catch (\Throwable $e) {
            $this->failFile($file, $e->getMessage());
        }

        return response()->json([
            'id'            => $file->id,
            'status'        => $file->status,
            'total_rows'    => $file->total_rows,
            'success_rows'  => $file->success_rows,
            'failed_rows'   => $file->failed_rows,
            'error_message' => $file->error_message,
        ], 201);
    }

    public function export(Request $request, string $type)
    {
        $exporter = $this->resolveExporter($type);
        abort_unless($exporter, 404, "Exporter for [$type] is not registered.");

        $headers = $exporter->headers();
        $name = "{$type}_export_" . now()->format('Ymd_His') . ".csv";

        // Create a file log entry first (direction=export)
        $disk = config('importer-exporter.disk', config('filesystems.default', 'local'));
        $file = IeFile::create([
            'type' => $type,
            'direction' => 'export',
            'status' => 'processing',
            'disk' => $disk,
            'path' => '',
            'original_name' => $name,
            'size' => null,
            'options' => $request->all(),
            'user_id' => optional($request->user())->id,
        ]);

        try {
            // Build CSV in a temp stream, then store to disk (more reliable than streaming)
            $stream = fopen('php://temp', 'r+');

            // UTF-8 BOM for Excel/Arabic
            fwrite($stream, "\xEF\xBB\xBF");

            // header row
            fputcsv($stream, $headers, ',', '"', '\\');

            $total = 0;
            $ok = 0;
            foreach ($exporter->source($request->all()) as $item) {
                $row = $exporter->map($item);
                // Normalize to scalars so fputcsv doesn't choke on enums/objects
                $row = array_map(function ($v) {
                    if ($v instanceof \BackedEnum) return $v->value;
                    if (is_bool($v)) return $v ? 1 : 0;
                    return is_scalar($v) || $v === null ? $v : (string)$v;
                }, $row);

                fputcsv($stream, $row, ',', '"', '\\');
                $total++;
                $ok++;
            }

            // Save to disk and close temp stream
            rewind($stream);
            $path = 'ie/exports/' . $name;
            Storage::disk($disk)->put($path, stream_get_contents($stream));
            fclose($stream);

            $size = Storage::disk($disk)->size($path);

            // Update file log
            $file->update([
                'status' => 'completed',
                'path' => $path,
                'size' => $size,
                'total_rows' => $total,
                'success_rows' => $ok,
                'failed_rows' => 0,
            ]);

            // Prepare headers
            $headersArr = [
                'Content-Type'        => 'text/csv; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$name}\"",
                'Cache-Control'       => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma'              => 'no-cache',
            ];

            // If the disk is local, serve via BinaryFileResponse so we can delete after send.
            $diskConfig = config("filesystems.disks.$disk");
            $isLocal = ($diskConfig['driver'] ?? null) === 'local';
            if ($isLocal) {
                $absolute = Storage::disk($disk)->path($path);
                return response()->download($absolute, $name, $headersArr)->deleteFileAfterSend(true);
            }

            // Non-local disks (e.g., s3) return a StreamedResponse; deleteFileAfterSend() is not available.
            // Consider a scheduled cleanup for old exports on non-local disks.
            return Storage::disk($disk)->download($path, $name, $headersArr);
        } catch (\Throwable $e) {
            // Mark as failed and rethrow for visibility
            $file->update(['status' => 'failed']);
            throw $e;
        }
    }

    public function files(Request $request)
    {
        $query = IeFile::query()->latest();

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        if ($request->filled('direction')) {
            $query->where('direction', $request->string('direction'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return $query->paginate($request->integer('per_page', 20));
    }

    public function show(string $id)
    {
        return IeFile::with('rows')->findOrFail($id);
    }

    // ----------------- helpers -----------------

    protected function resolveImporter(string $type)
    {
        $map = config('importer-exporter.importers', []);
        return isset($map[$type]) ? app($map[$type]) : null;
    }

    protected function resolveExporter(string $type)
    {
        $map = config('importer-exporter.exporters', []);
        return isset($map[$type]) ? app($map[$type]) : null;
    }

    protected function processNow(IeFile $file): void
    {
        $importer = $this->resolveImporter($file->type);
        if (!$importer || !method_exists($importer, 'headers')) {
            $this->failFile($file, "Importer for [{$file->type}] is not registered.");
            return;
        }

        $disk = config('importer-exporter.disk');
        $stream = Storage::disk($disk)->readStream($file->path);
        if (!$stream) {
            $this->failFile($file, 'The uploaded file could not be read from the storage disk.');
            return;
        }

        // Header row
        $rawHeaders = $this->readCsvRow($stream);
        if ($rawHeaders === false || $this->isBlankRow($rawHeaders)) {
            fclose($stream);
            $this->failFile($file, 'The file is empty. A header row is required.');
            return;
        }

        $expected = $importer->headers();
        $headers = $this->normalizeHeaders($rawHeaders, $expected);
        $missing = array_values(array_diff($expected, $headers));

        if ($missing) {
            fclose($stream);
            $this->failFile($file, sprintf(
                'Header mismatch. Missing column(s): %s. Expected: %s. Found: %s.',
                implode(', ', $missing),
                implode(', ', $expected),
                implode(', ', $headers)
            ));
            return;
        }

        $total = $ok = $fail = 0;
        $rowIndex = 2; // CSV row number (including header)

        while (($row = $this->readCsvRow($stream)) !== false) {
            // Trailing newlines and separator lines produce a single null cell.
            if ($this->isBlankRow($row)) {
                continue;
            }

            $total++;

            if (count($row) !== count($headers)) {
                $file->rows()->create([
                    'file_id'      => $file->id,
                    'row_index'    => $rowIndex++,
                    'payload'      => ['raw' => $row],
                    'status'       => 'failed',
                    'message'      => sprintf('Expected %d columns, found %d.', count($headers), count($row)),
                    'processed_at' => now(),
                ]);
                $fail++;
                continue;
            }

            $assoc = array_combine($headers, array_map(fn($v) => ($v === '' || $v === null) ? null : $v, $row));

            // Optional validation if your importer has rules()
            $errors = null;
            if (method_exists($importer, 'rules')) {
                $validator = \Validator::make($assoc, $importer->rules());
                if ($validator->fails()) {
                    $errors = $validator->errors()->toJson();
                }
            }

            if ($errors) {
                $file->rows()->create([
                    'file_id'     => $file->id,
                    'row_index'    => $rowIndex++,
                    'payload'      => $assoc,
                    'status'       => 'failed',
                    'message'      => $errors,
                    'processed_at' => now(),
                ]);
                $fail++;
                continue;
            }

            try {
                $payload = method_exists($importer, 'map') ? $importer->map($assoc) : $assoc;
                if (method_exists($importer, 'persist')) {
                    $importer->persist($payload);
                }

                $file->rows()->create([
                    'file_id'      => $file->id,
                    'row_index'    => $rowIndex++,
                    'payload'      => $assoc,
                    'status'       => 'processed',
                    'processed_at' => now(),
                ]);
                $ok++;
            } catch (\Throwable $e) {
                $file->rows()->create([
                    'file_id'      => $file->id,
                    'row_index'    => $rowIndex++,
                    'payload'      => $assoc,
                    'status'       => 'failed',
                    'message'      => $e->getMessage(),
                    'processed_at' => now(),
                ]);
                $fail++;
            }
        }

        fclose($stream);

        $file->update([
            'status'        => $fail === 0 ? 'completed' : ($ok > 0 ? 'partial' : 'failed'),
            'total_rows'    => $total,
            'success_rows'  => $ok,
            'failed_rows'   => $fail,
            'error_message' => $total === 0 ? 'The file contains a header row but no data rows.' : null,
        ]);
    }

    /**
     * Mark the whole file as failed and record why, so the UI can show a reason
     * instead of a bare "failed" status.
     */
    protected function failFile(IeFile $file, string $message): void
    {
        $file->update([
            'status'        => 'failed',
            'error_message' => $message,
        ]);
    }

    /**
     * Read one CSV record, pinning the escape character so PHP 8.4 does not emit
     * a deprecation for the implicit default.
     *
     * @return list<string|null>|false
     */
    protected function readCsvRow($stream): array|false
    {
        return fgetcsv($stream, 0, ',', '"', '\\');
    }

    /**
     * @param  list<string|null>  $row
     */
    protected function isBlankRow(array $row): bool
    {
        return $row === [] || (count($row) === 1 && ($row[0] === null || trim((string) $row[0]) === ''));
    }

    /**
     * Reconcile the header row found in the file with the header row the importer
     * declares. Strips the UTF-8 BOM Excel prepends, trims stray whitespace, and
     * matches case-insensitively — mapping each match back to the importer's
     * canonical spelling so row keys line up with rules() and map().
     *
     * Column order is not significant; unknown columns are preserved and ignored
     * downstream.
     *
     * @param  list<string|null>  $rawHeaders
     * @param  list<string>  $expected
     * @return list<string>
     */
    protected function normalizeHeaders(array $rawHeaders, array $expected): array
    {
        $canonical = [];
        foreach ($expected as $name) {
            $canonical[mb_strtolower(trim($name))] = $name;
        }

        $headers = [];
        foreach ($rawHeaders as $index => $header) {
            $header = (string) $header;

            if ($index === 0 && str_starts_with($header, self::UTF8_BOM)) {
                $header = substr($header, strlen(self::UTF8_BOM));
            }

            $header = trim($header);
            $headers[] = $canonical[mb_strtolower($header)] ?? $header;
        }

        return $headers;
    }

    // src/Http/Controllers/ImportExportController.php

    public function download(string $id)
    {
        $file = IeFile::query()->whereKey($id)->firstOrFail();

        abort_unless(
            $file->direction === 'export' && $file->status === 'completed' && $file->path,
            404
        );

        // ✅ use the disk stored with the file, not the current config
        $disk = $file->disk ?: config('importer-exporter.disk', config('filesystems.default', 'local'));

        $name = $file->original_name ?: basename($file->path);
        $headers = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
            'Cache-Control'       => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma'              => 'no-cache',
        ];

        // ✅ ensure it exists on that disk
        if (!\Storage::disk($disk)->exists($file->path)) {
            abort(404, 'Export file is missing on disk.');
        }

        $diskConfig = config("filesystems.disks.$disk");
        $isLocal    = ($diskConfig['driver'] ?? null) === 'local';

        if ($isLocal) {
            $absolute = \Storage::disk($disk)->path($file->path);
            return response()->download($absolute, $name, $headers);
        }

        return \Storage::disk($disk)->download($file->path, $name, $headers);
    }
}