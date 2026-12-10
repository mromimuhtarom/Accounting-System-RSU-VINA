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
            ? ['Kode' => 10, 'Keterangan' => 83, 'N.Dokter' => 15, 'HD' => 14, 'RS' => 14, 'Jumlah' => 26]
            : ['Kode' => 10, 'KETERANGAN' => 115, 'JUMLAH' => 23];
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
        $title = "A1:{$amount}2";
        $sheet->mergeCells($title)->setCellValue('A1', mb_strtoupper(trim("{$name} {$month}")));
        $this->colorBand($sheet, $title, '163451', 'FFFFFF');
        $sheet->getStyle('A1')->getFont()->setSize(18);
        $sheet->getStyle('A1')->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->getRowDimension(2)->setRowHeight(18);
        $sheet->freezePane('A4');
        $sheet->setShowGridlines(false);
        $sheet->getTabColor()->setRGB($name === 'Pemasukan' ? '197565' : 'A85D35');
        foreach (array_values($columns) as $index => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth($width);
        }
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);

        $row = 4;
        $monthlyRanges = [];
        $lastBalanceRow = null;
        $lastBalanceDate = null;
        $days = $transactions->chunkWhile(fn ($transaction, $key, $day) => $transaction->date === $day->first()->date);
        foreach ($days as $day) {
            $date = $day->first()->date;
            $dateLabel = CarbonImmutable::parse($date)->locale('id')
                ->isoFormat($name === 'Pemasukan' ? 'dddd DD MMMM YYYY' : 'dddd, DD MMMM YYYY');
            if ($name === 'Pemasukan') {
                $day = $day->sortByDesc('opening');
            }
            $dateBand = "A{$row}:{$amount}{$row}";
            $sheet->mergeCells($dateBand)->setCellValue("A{$row}", $dateLabel);
            $this->colorBand($sheet, $dateBand, 'DBEAF5', '163451');
            $sheet->getRowDimension($row)->setRowHeight(19);
            $header = ++$row;
            $sheet->fromArray(array_keys($columns), null, "A{$row}");
            $this->colorBand($sheet, "A{$row}:{$amount}{$row}", '244C6B', 'FFFFFF');
            $sheet->getStyle("A{$row}:{$amount}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $first = ++$row;
            $openingCount = 0;

            foreach ($day as $transaction) {
                foreach ($transaction->cells as $column => $value) {
                    $sheet->setCellValueExplicit("{$column}{$row}", (string) $value, DataType::TYPE_STRING);
                }
                $sheet->setCellValue("{$amount}{$row}", (float) $transaction->amount);
                if ($transaction->opening ?? false) {
                    $openingCount++;
                    $this->colorBand($sheet, "A{$row}:{$amount}{$row}", 'E1F2ED', '155548');
                } elseif (($row - $first) % 2 === 0) {
                    $sheet->getStyle("A{$row}:{$amount}{$row}")->getFill()->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setRGB('F3F7FA');
                }
                $row++;
            }

            $last = $row - 1;
            $firstMovement = $first + $openingCount;
            if ($firstMovement <= $last) {
                $monthlyRanges[] = "{$amount}{$firstMovement}:{$amount}{$last}";
            }
            $sheet->getStyle("A{$first}:A{$last}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("B{$first}:B{$last}")->getAlignment()->setWrapText(true);
            $sheet->mergeCells("A{$row}:{$beforeAmount}{$row}")
                ->setCellValue("A{$row}", $openingCount ? 'Saldo Harian' : "Total {$name} Harian")
                ->setCellValue("{$amount}{$row}", "=SUM({$amount}{$first}:{$amount}{$last})");
            $this->colorBand($sheet, "A{$row}:{$amount}{$row}", 'FFF0C9', '5F4210');
            $sheet->getStyle("A{$header}:{$amount}{$row}")->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('C1CED9');
            if ($openingCount) {
                $lastBalanceRow = $row;
                $lastBalanceDate = $dateLabel;
            }
            $row += 2;
        }

        if ($row === 4) {
            $sheet->mergeCells("A4:{$amount}4")->setCellValue('A4', 'Belum ada data '.strtolower($name).'.');
            $row = 6;
        }

        $sheet->mergeCells("A{$row}:{$beforeAmount}{$row}")->setCellValue("A{$row}", 'TOTAL '.strtoupper($name).' BULAN INI')
            ->setCellValue("{$amount}{$row}", $monthlyRanges ? '=SUM('.implode(',', $monthlyRanges).')' : 0);
        $this->colorBand($sheet, "A{$row}:{$amount}{$row}", '197565', 'FFFFFF');
        if ($lastBalanceRow !== null) {
            $row++;
            $sheet->mergeCells("A{$row}:{$beforeAmount}{$row}")
                ->setCellValue("A{$row}", 'SALDO TERCATAT PER '.mb_strtoupper($lastBalanceDate))
                ->setCellValue("{$amount}{$row}", "={$amount}{$lastBalanceRow}");
            $this->colorBand($sheet, "A{$row}:{$amount}{$row}", 'D5EDE7', '155548');
        }
        $sheet->getStyle("{$amount}4:{$amount}{$row}")->getNumberFormat()->setFormatCode('"Rp"* #,##0.00');
    }

    private function colorBand(Worksheet $sheet, string $range, string $background, string $text): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => $text]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $background]],
        ]);
    }
}
