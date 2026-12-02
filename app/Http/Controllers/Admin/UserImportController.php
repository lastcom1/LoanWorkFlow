<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use App\Services\UserImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class UserImportController extends Controller
{
    public const SESSION_UPLOAD = 'user_import.upload';

    public const SESSION_RESULT = 'user_import.result';

    public function __construct(private UserImportService $imports) {}

    public function show()
    {
        return view('admin.users.import.upload');
    }

    public function template()
    {
        return response($this->imports->templateCsv(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="user-import-template.csv"',
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'max:2048'],
        ]);

        $file = $request->file('file');
        $extension = strtolower((string) $file->getClientOriginalExtension());
        if (in_array($extension, ['xlsx', 'xls'], true)) {
            return back()->withErrors([
                'file' => 'XLSX and XLS are not supported. No spreadsheet package is installed. Export the loan portal file as CSV and upload that.',
            ]);
        }
        if (! in_array($extension, ['csv', 'txt'], true)) {
            return back()->withErrors([
                'file' => 'Upload a CSV file with the loan portal header: '.implode(',', UserImportService::HEADERS).'.',
            ]);
        }

        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            return back()->withErrors(['file' => 'The file could not be read.']);
        }

        try {
            $rows = $this->imports->parse($contents);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        $request->session()->forget(self::SESSION_RESULT);
        $request->session()->put(self::SESSION_UPLOAD, [
            'token' => bin2hex(random_bytes(20)),
            'filename' => $this->cleanFilename($file->getClientOriginalName()),
            'rows' => $rows,
            'role_map' => [],
            'branch_fallback' => null,
        ]);

        return redirect()->route('admin.users.import.preview');
    }

    public function preview(Request $request)
    {
        $upload = $this->upload($request);
        if ($upload instanceof RedirectResponse) {
            return $upload;
        }

        return view('admin.users.import.preview', $this->previewData($request, $upload));
    }

    public function refresh(Request $request)
    {
        $upload = $this->upload($request);
        if ($upload instanceof RedirectResponse) {
            return $upload;
        }
        if ($request->input('token') !== ($upload['token'] ?? null)) {
            return redirect()->route('admin.users.import.show')->withErrors([
                'file' => 'This preview expired. Upload the file again.',
            ]);
        }

        [$roleMap, $fallback] = $this->mappingFromRequest($request);
        $upload['role_map'] = $roleMap;
        $upload['branch_fallback'] = $fallback;
        $request->session()->put(self::SESSION_UPLOAD, $upload);

        return redirect()->route('admin.users.import.preview');
    }

    public function commit(Request $request)
    {
        $upload = $request->session()->get(self::SESSION_UPLOAD);
        if (! is_array($upload) || empty($upload['token']) || ! is_array($upload['rows'] ?? null)) {
            return redirect()->route('admin.users.import.show')->withErrors([
                'file' => 'Nothing to import. Upload a CSV first.',
            ]);
        }
        if ($request->input('token') !== $upload['token']) {
            return redirect()->route('admin.users.import.show')->withErrors([
                'file' => 'This preview expired. Upload the file again.',
            ]);
        }
        if (! $request->boolean('confirm')) {
            return redirect()->route('admin.users.import.preview')->withErrors([
                'confirm' => 'Check the confirmation box before creating users.',
            ]);
        }

        [$roleMap, $fallback] = $this->mappingFromRequest($request);

        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        // Drop the upload before creating anyone so a second submit cannot repeat it.
        $request->session()->forget(self::SESSION_UPLOAD);

        $result = $this->imports->commit(
            $upload['rows'],
            $roleMap,
            $fallback,
            $request->user(),
            $upload['filename'] ?? null,
        );

        $request->session()->put(self::SESSION_RESULT, $result);

        return redirect()->route('admin.users.import.result');
    }

    public function result(Request $request)
    {
        $result = $request->session()->get(self::SESSION_RESULT);
        if (! is_array($result) || ! isset($result['rows'], $result['counts'])) {
            return redirect()->route('admin.users.import.show')->withErrors([
                'file' => 'There is no import report yet. Upload a CSV first.',
            ]);
        }

        return view('admin.users.import.result', ['result' => $result]);
    }

    public function download(Request $request)
    {
        $result = $request->session()->get(self::SESSION_RESULT);
        if (! is_array($result) || ! isset($result['rows'])) {
            return redirect()->route('admin.users.import.show')->withErrors([
                'file' => 'There is no import report to download. Run an import first.',
            ]);
        }

        $csv = $this->imports->reportCsv($result);
        $name = 'user-import-report-'.now()->format('Ymd_His').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    /**
     * @return array<string, mixed>|RedirectResponse
     */
    private function upload(Request $request): array|RedirectResponse
    {
        $upload = $request->session()->get(self::SESSION_UPLOAD);
        if (! is_array($upload) || empty($upload['token']) || ! is_array($upload['rows'] ?? null)) {
            return redirect()->route('admin.users.import.show')->withErrors([
                'file' => 'Upload a CSV file to preview the import.',
            ]);
        }

        return $upload;
    }

    /**
     * @param  array<string, mixed>  $upload
     * @return array<string, mixed>
     */
    private function previewData(Request $request, array $upload): array
    {
        $classified = $this->imports->classify(
            $upload['rows'],
            is_array($upload['role_map'] ?? null) ? $upload['role_map'] : [],
            $upload['branch_fallback'] ?? null,
            $request->user(),
        );

        $assignable = array_flip($request->user()->assignableRoles());

        return [
            'upload' => $upload,
            'classified' => $classified,
            'branches' => Branch::query()->orderBy('name')->get(),
            'roleOptions' => array_intersect_key(User::roleOptions(), $assignable),
        ];
    }

    /**
     * @return array{0: array<string, string>, 1: ?int}
     */
    private function mappingFromRequest(Request $request): array
    {
        $actor = $request->user();
        $assignable = $actor->assignableRoles();
        $raw = $request->input('role_map', []);
        if (! is_array($raw)) {
            throw ValidationException::withMessages([
                'role_map' => 'Role mapping was not sent correctly. Update the preview and try again.',
            ]);
        }

        $roleMap = [];
        foreach ($raw as $key => $value) {
            $incoming = $this->imports->decodeRoleInputKey((string) $key);
            if ($incoming === null) {
                continue;
            }
            $value = is_string($value) ? $value : '';
            if ($value === '' || $value === UserImportService::ROLE_SKIP) {
                $roleMap[$incoming] = $value;

                continue;
            }
            if (! in_array($value, $assignable, true)) {
                abort(403, 'You cannot assign that role.');
            }
            $roleMap[$incoming] = $value;
        }

        $fallbackInput = $request->input('branch_fallback');
        $fallbackId = null;
        if ($fallbackInput !== null && $fallbackInput !== '') {
            $branch = Branch::query()->find($fallbackInput);
            if (! $branch) {
                throw ValidationException::withMessages([
                    'branch_fallback' => 'Choose a branch that exists.',
                ]);
            }
            $fallbackId = $branch->id;
        }

        return [$roleMap, $fallbackId];
    }

    private function cleanFilename(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\w.\- ()]+/u', '', $name) ?? '';
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        return mb_substr($name, 0, 180);
    }
}
