<?php

namespace App\Services\DataTransfer;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class DealerTemplateService
{
    public function create(string $format): array
    {
        $format = strtolower($format);
        if (! in_array($format, ['xlsx', 'csv', 'json'], true)) {
            throw new \InvalidArgumentException('Định dạng template Dealer không được hỗ trợ.');
        }
        $fields = DealerDataContract::fields();
        $dir = 'data-imports/dealer/templates/'.Str::uuid();
        Storage::disk('local')->makeDirectory($dir);
        $name = 'dealer-template-v'.DealerDataContract::VERSION.'.'.$format;
        $path = Storage::disk('local')->path($dir.'/'.$name);
        if ($format === 'xlsx') {
            $book = new Spreadsheet;
            $data = $book->getActiveSheet();
            $data->setTitle('Dealers');
            foreach ($fields as $i => $field) {
                $data->setCellValue([$i + 1, 1], $field);
            }
            $instructions = $book->createSheet();
            $instructions->setTitle('Instructions');
            $rows = array_merge([['field', 'required', 'type', 'example', 'rule']], array_map('array_values', DealerDataContract::instructions()));
            foreach ($rows as $r => $row) {
                foreach ($row as $c => $value) {
                    $instructions->setCellValue([$c + 1, $r + 1], $value);
                }
            }
            $book->setActiveSheetIndex(0);
            (new Xlsx($book))->save($path);
            $book->disconnectWorksheets();
        } elseif ($format === 'csv') {
            $fp = fopen($path, 'wb');
            fwrite($fp, "\xEF\xBB\xBF");
            fputcsv($fp, $fields, escape: '');
            fclose($fp);
        } else {
            file_put_contents($path, json_encode(['__contract' => 'DEALER_DATA_EDIT_V1', 'contract_version' => DealerDataContract::VERSION,
                'fields' => $fields, 'instructions' => DealerDataContract::instructions(), 'rows' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }

        return [$path, $name];
    }
}
