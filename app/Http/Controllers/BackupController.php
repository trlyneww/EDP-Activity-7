<?php

namespace App\Http\Controllers;

use App\Services\BackupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BackupController extends Controller
{
    public function index(BackupService $backups): Response
    {
        return Inertia::render('Backups/Index', [
            'snapshots' => $backups->listSnapshots(),
            'locations' => [
                'local' => $backups->getLocalRoot(),
                'external' => $backups->getExternalRoot(),
            ],
        ]);
    }

    public function store(Request $request, BackupService $backups): RedirectResponse
    {
        $label = (string) $request->input('label', 'manual');

        try {
            $result = $backups->createSnapshot($label);
        } catch (Throwable $e) {
            return back()->with('error', 'Backup failed: '.$e->getMessage());
        }

        $mirrorText = $result['mirrored']
            ? 'and mirrored to external storage'
            : '(saved locally; external folder unavailable)';

        return back()->with('success', "Backup {$result['snapshot']} created {$mirrorText}.");
    }

    public function download(string $snapshot, string $format, BackupService $backups): BinaryFileResponse
    {
        $path = $backups->resolveDownloadPath($snapshot, $format);
        $ext = pathinfo($path, PATHINFO_EXTENSION);

        return response()->download($path, "{$snapshot}.{$ext}");
    }

    public function restore(string $snapshot, BackupService $backups): RedirectResponse
    {
        try {
            $result = $backups->restoreSnapshot($snapshot);
        } catch (Throwable $e) {
            return back()->with('error', 'Restore failed: '.$e->getMessage());
        }

        return back()->with(
            'success',
            "Database restored from {$result['restored']}. Safety backup created: {$result['safety_snapshot']}."
        );
    }
}
