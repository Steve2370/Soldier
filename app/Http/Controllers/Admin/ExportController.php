<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Insights\SpreadsheetExport;
use App\Services\Logs\ActivityLogService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Export Excel des chiffres du tableau de bord. */
final class ExportController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'periode' => ['nullable', 'in:'.implode(',', array_keys(SpreadsheetExport::PERIODS))],
            'identites' => ['nullable', 'boolean'],
        ]);
        $export = new SpreadsheetExport($data['periode'] ?? '30j', (bool) ($data['identites'] ?? false));

        // Un fichier avec des noms quitte la plateforme : on garde la trace de qui l'a sorti.
        ActivityLogService::log('admin_export_excel', 'Export Excel : '.SpreadsheetExport::PERIODS[$export->period]
            .($export->identities ? ', avec noms et courriels' : ', sans noms'));

        return response()->streamDownload(function () use ($export): void {
            $out = fopen('php://output', 'wb');
            $export->write($out);
            fclose($out);
        }, $export->filename(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
