<?php

namespace App\Services\Import;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportTemplateDownloader
{
    public function download(string $filename, array $headers, array $exampleRow): StreamedResponse
    {
        return $this->downloadSheets($filename, [[
            'name' => 'Template',
            'headers' => $headers,
            'example' => $exampleRow,
        ]]);
    }

    public function downloadSheets(string $filename, array $sheets): StreamedResponse
    {
        return response()->streamDownload(function () use ($sheets): void {
            $writer = new XlsxWriter;
            $writer->openToFile('php://output');
            foreach (array_values($sheets) as $index => $sheet) {
                $worksheet = $index === 0
                    ? $writer->getCurrentSheet()
                    : $writer->addNewSheetAndMakeItCurrent();
                $worksheet->setName($sheet['name']);
                $writer->addRow(Row::fromValues($sheet['headers']));
                $writer->addRow(Row::fromValues($sheet['example'] ?? array_fill(0, count($sheet['headers']), '')));
            }
            $writer->close();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
