<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\LazyCollection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExpenseReportExcel
{
    public function download(LazyCollection $expenses): StreamedResponse
    {
        $book = new Spreadsheet;
        $months = $expenses->chunkWhile(fn ($expense, $key, $month) =>
            substr($expense->expense_date, 0, 7) === substr($month->first()->expense_date, 0, 7));
        $hasExpenses = false;
        foreach ($months as $month) {
            $sheet = $hasExpenses ? $book->createSheet() : $book->getActiveSheet();
            $label = CarbonImmutable::parse($month->first()->expense_date)->locale('id')->isoFormat('MMMM YYYY');
            $this->writeMonth($sheet->setTitle($label), $month, 'PENGELUARAN '.mb_strtoupper($label));
            $hasExpenses = true;
        }
        if (!$hasExpenses) {
            $this->writeMonth($book->getActiveSheet()->setTitle('Pengeluaran'), LazyCollection::empty(), 'PENGELUARAN');
        }

        return response()->streamDownload(function () use ($book) {
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'Laporan_Pengeluaran.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function writeMonth(Worksheet $sheet, LazyCollection $expenses, string $title): void
    {
        $sheet->mergeCells('A1:C1')->setCellValue('A1', $title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(18);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->getColumnDimension('A')->setWidth(13);
        $sheet->getColumnDimension('B')->setWidth(95);
        $sheet->getColumnDimension('C')->setWidth(25);
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);

        $row = 3;
        foreach ($expenses->groupBy('expense_date') as $date => $day) {
            $sheet->mergeCells("A{$row}:C{$row}")
                ->setCellValue("A{$row}", CarbonImmutable::parse($date)->locale('id')->isoFormat('dddd, DD MMMM YYYY'));
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $header = ++$row;
            $sheet->fromArray(['Kode', 'KETERANGAN', 'JUMLAH'], null, "A{$row}");
            $sheet->getStyle("A{$row}:C{$row}")->getFont()->setBold(true);
            $sheet->getStyle("A{$row}:C{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $first = ++$row;

            foreach ($day as $expense) {
                $sheet->setCellValueExplicit("A{$row}", $expense->code ?? '', DataType::TYPE_STRING)
                    ->setCellValueExplicit("B{$row}", (string) $expense->description, DataType::TYPE_STRING)
                    ->setCellValue("C{$row}", (float) $expense->amount);
                if (($row - $first) % 2 === 0) {
                    $sheet->getStyle("A{$row}:C{$row}")->getFill()->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setRGB('F4F5F7');
                }
                $row++;
            }

            $last = $row - 1;
            $sheet->getStyle("A{$first}:A{$last}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$first}:B{$last}")->getAlignment()->setWrapText(true);
            $sheet->mergeCells("A{$row}:B{$row}")->setCellValue("A{$row}", 'Subtotal Harian')
                ->setCellValue("C{$row}", "=SUBTOTAL(9,C{$first}:C{$last})");
            $sheet->getStyle("A{$row}:C{$row}")->getFont()->setBold(true);
            $sheet->getStyle("A{$header}:C{$row}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            $row += 2;
        }

        if ($expenses->isEmpty()) {
            $sheet->mergeCells('A3:C3')->setCellValue('A3', 'Belum ada data pengeluaran.');
            $row = 5;
        }

        $last = $row - 1;
        $sheet->mergeCells("A{$row}:B{$row}")->setCellValue("A{$row}", 'TOTAL PENGELUARAN BULAN INI')
            ->setCellValue("C{$row}", "=SUBTOTAL(9,C3:C{$last})");
        $sheet->getStyle("A{$row}:C{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:C{$row}")->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle("C3:C{$row}")->getNumberFormat()->setFormatCode('"Rp"* #,##0.00');

    }
}
