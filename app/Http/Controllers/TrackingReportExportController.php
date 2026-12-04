<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\TrackingReports;
use App\Support\Branches;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;

/**
 * Excel / PDF downloads of the stock-tracking reports, with the same filters
 * (and the same branch limits) as the Reports screen.
 */
class TrackingReportExportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_if(Gate::denies('transfer_access'), 403);

        $data = $request->validate([
            'tab' => ['required', 'in:' . implode(',', array_keys(TrackingReports::TITLES))],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'warehouse' => ['nullable', 'integer'],
            'action' => ['nullable', 'string'],
            'format' => ['required', 'in:xlsx,pdf'],
        ]);

        $from = Carbon::parse($data['from'] ?? today()->startOfMonth());
        $to = Carbon::parse($data['to'] ?? today());
        $warehouse = isset($data['warehouse']) && Branches::allows((int) $data['warehouse']) ? (int) $data['warehouse'] : null;
        $reports = new TrackingReports($from->min($to), $to->max($from), $warehouse);

        [$headings, $rows, $summary] = $reports->table($data['tab'], $data['action'] ?? null);

        $title = TrackingReports::TITLES[$data['tab']];
        $period = in_array($data['tab'], ['value'], true)
            ? 'As at ' . now()->format('j M Y H:i')
            : $from->min($to)->format('j M Y') . ' – ' . $to->max($from)->format('j M Y');
        $scope = $reports->locations()->count() === 1 ? $reports->locations()->first()->name : 'All locations';
        $filename = 'sparkle-' . str($title)->slug() . '-' . now()->format('Y-m-d');

        return $data['format'] === 'xlsx'
            ? $this->excel($filename, $title, "{$period} · {$scope}", $headings, $rows, $summary)
            : $this->pdf($filename, $title, "{$period} · {$scope}", $headings, $rows, $summary);
    }

    private function excel(string $filename, string $title, string $subtitle, array $headings, iterable $rows, array $summary): Response
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle(substr($title, 0, 31));

        $sheet->setCellValue('A1', "Sparkle Salons – {$title}");
        $sheet->setCellValue('A2', $subtitle);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $row = 4;
        foreach ($summary as $label => $value) {
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue("B{$row}", $value);
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $row++;
        }

        $row++;
        $sheet->fromArray($headings, null, "A{$row}");
        $headerRange = "A{$row}:" . $sheet->getHighestColumn() . $row;
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('2563EB');
        $sheet->freezePane('A' . ($row + 1));

        $sheet->fromArray(collect($rows)->map(fn ($r) => array_values($r))->all(), null, 'A' . ($row + 1));

        foreach (range('A', $sheet->getHighestColumn()) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return response()->streamDownload(fn () => (new Xlsx($book))->save('php://output'), "{$filename}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function pdf(string $filename, string $title, string $subtitle, array $headings, iterable $rows, array $summary): Response
    {
        $pdf = PDF::loadView('exports.tracking-report', compact('title', 'subtitle', 'headings', 'rows', 'summary'), [], [
            'format' => 'A4-L',
            'margin_top' => 12,
            'margin_bottom' => 12,
            'margin_left' => 10,
            'margin_right' => 10,
        ]);

        // stream() echoes the file itself and returns nothing; build a real response instead.
        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$filename}.pdf\"",
        ]);
    }
}
