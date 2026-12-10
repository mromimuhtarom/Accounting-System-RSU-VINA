<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\LazyCollection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransactionReportExcel
{
    public function download(LazyCollection $transactions, bool $income = false): StreamedResponse
    {
        $name = $income ? 'Pemasukan' : 'Pengeluaran';
        $columns = $income
            ? ['Kode' => 13, 'Keterangan' => 95, 'N.Dokter' => 20, 'HD' => 16, 'RS' => 16, 'Jumlah' => 25]
            : ['Kode' => 13, 'KETERANGAN' => 95, 'JUMLAH' => 25];
        $book = new Spreadsheet;
        $months = $transactions->chunkWhile(fn ($transaction, $key, $month) =>
            substr($transaction->date, 0, 7) === substr($month->first()->date, 0, 7));
        $hasTransactions = false;
        foreach ($months as $month) {
            $sheet = $hasTransactions ? $book->createSheet() : $book->getActiveSheet();
            $label = CarbonImmutable::parse($month->first()->date)->locale('id')->isoFormat('MMMM YYYY');
            $this->writeMonth($sheet->setTitle($label), $month, $columns, $name, $label);
            $hasTransactions = true;
        }
        if (!$hasTransactions) {
            $this->writeMonth($book->getActiveSheet()->setTitle($name), LazyCollection::empty(), $columns, $name);
        }

        return response()->streamDownload(function () use ($book) {
            try {
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, "Laporan_{$name}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function writeMonth(Worksheet $sheet, LazyCollection $transactions, array $columns, string $name, string $month = ''): void
    {
        $amount = Coordinate::stringFromColumnIndex(count($columns));
        $beforeAmount = Coordinate::stringFromColumnIndex(count($columns) - 1);
        $sheet->mergeCells("A1:{$amount}1")->setCellValue('A1', mb_strtoupper(trim("{$name} {$month}")));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(18);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(30);
        foreach (array_values($columns) as $index => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth($width);
        }
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);

        $row = 3;
        $days = $transactions->chunkWhile(fn ($transaction, $key, $day) => $transaction->date === $day->first()->date);
        foreach ($days as $day) {
            $date = $day->first()->date;
            if ($name === 'Pemasukan') {
                $day = $day->sortByDesc('opening');
            }
            $sheet->mergeCells("A{$row}:{$amount}{$row}")
                ->setCellValue("A{$row}", CarbonImmutable::parse($date)->locale('id')->isoFormat('dddd, DD MMMM YYYY'));
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $header = ++$row;
            $sheet->fromArray(array_keys($columns), null, "A{$row}");
            $sheet->getStyle("A{$row}:{$amount}{$row}")->getFont()->setBold(true);
            $sheet->getStyle("A{$row}:{$amount}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $first = ++$row;

            foreach ($day as $transaction) {
                foreach ($transaction->cells as $column => $value) {
                    $sheet->setCellValueExplicit("{$column}{$row}", (string) $value, DataType::TYPE_STRING);
                }
                $sheet->setCellValue("{$amount}{$row}", (float) $transaction->amount);
                if ($transaction->opening ?? false) {
                    $sheet->getStyle("A{$row}:{$amount}{$row}")->getFont()->setBold(true);
                }
                if (($row - $first) % 2 === 0) {
                    $sheet->getStyle("A{$row}:{$amount}{$row}")->getFill()->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setRGB('F4F5F7');
                }
                $row++;
            }

            $last = $row - 1;
            $sheet->getStyle("A{$first}:A{$last}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$first}:B{$last}")->getAlignment()->setWrapText(true);
            $sheet->mergeCells("A{$row}:{$beforeAmount}{$row}")->setCellValue("A{$row}", 'Subtotal Harian')
                ->setCellValue("{$amount}{$row}", "=SUBTOTAL(9,{$amount}{$first}:{$amount}{$last})");
            $sheet->getStyle("A{$row}:{$amount}{$row}")->getFont()->setBold(true);
            $sheet->getStyle("A{$header}:{$amount}{$row}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            $row += 2;
        }

        if ($row === 3) {
            $sheet->mergeCells("A3:{$amount}3")->setCellValue('A3', 'Belum ada data '.strtolower($name).'.');
            $row = 5;
        }

        $last = $row - 1;
        $sheet->mergeCells("A{$row}:{$beforeAmount}{$row}")->setCellValue("A{$row}", 'TOTAL '.strtoupper($name).' BULAN INI')
            ->setCellValue("{$amount}{$row}", "=SUBTOTAL(9,{$amount}3:{$amount}{$last})");
        $sheet->getStyle("A{$row}:{$amount}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$amount}{$row}")->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle("{$amount}3:{$amount}{$row}")->getNumberFormat()->setFormatCode('"Rp"* #,##0.00');
    }
}
