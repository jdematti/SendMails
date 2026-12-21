<?php
declare(strict_types=1);

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

final class XlsxExport
{
    /** Explicit fields keep internal columns and credentials out of the workbook. */
    public static function columns(string $name, array $columns, iterable $records): never
    {
        $rows = (static function () use ($columns, $records): Generator {
            foreach ($records as $record) {
                $row = [];
                foreach ($columns as $field => $title) $row[] = $record[$field] ?? '';
                yield $row;
            }
        })();
        self::download($name, array_values($columns), $rows);
    }

    public static function batches(string $name, iterable $records, bool $invoice, bool $whatsapp): never
    {
        $columns = ['id'=>'ID','created_at'=>'Creado','first_scheduled_at'=>'Programado desde',
            'last_scheduled_at'=>'Programado hasta','name'=>'Envío','template_name'=>'Plantilla','status'=>'Estado'];
        if ($invoice && !$whatsapp) $columns['due_date']='Vencimiento';
        $columns += ['total_queued'=>'Total','total_sent'=>'Enviados','total_failed'=>'Fallidos',
            'pending_count'=>'Pendientes','sending_count'=>'En proceso','skipped_count'=>'Omitidos'];
        if ($whatsapp) $columns += ['total_delivered'=>'Entregados','total_read'=>'Leídos'];
        self::columns($name,$columns,$records);
    }

    public static function download(string $name, array $headers, iterable $rows): never
    {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $writer = new Writer();
        $writer->openToBrowser($name . '-' . date('Y-m-d-His') . '.xlsx');
        header('Cache-Control: private, no-store');
        $sheet = $writer->getCurrentSheet();
        self::header($writer, $sheet, $headers);
        foreach ($rows as $values) {
            if ($sheet->getWrittenRowCount() >= 1048576) {
                self::filter($sheet, count($headers));
                $sheet = $writer->addNewSheetAndMakeItCurrent();
                self::header($writer, $sheet, $headers);
            }
            $writer->addRow(self::row($values));
        }
        self::filter($sheet, count($headers));
        $writer->close();
        exit;
    }

    private static function header(Writer $writer, Sheet $sheet, array $headers): void
    {
        $sheet->setSheetView((new SheetView())->setFreezeRow(2));
        foreach ($headers as $i => $title) {
            $width = match (true) {
                (bool) preg_match('/error|motivo/i', $title) => 65,
                (bool) preg_match('/cliente|destino|correo|email|nombre|envío|mensaje|asunto/i', $title) => 36,
                default => 23,
            };
            $sheet->setColumnWidth($width, $i + 1);
        }
        $heading = (new Style())->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('145D65');
        $writer->addRow(self::row($headers, $heading));
    }

    private static function filter(Sheet $sheet, int $columns): void
    {
        $sheet->setAutoFilter(new AutoFilter(0, 1, $columns-1, $sheet->getWrittenRowCount()));
    }

    private static function row(array $values, ?Style $style = null): Row
    {
        // Never infer formulas or numbers from customer-supplied text.
        return new Row(array_map(static function ($value) use ($style): Cell {
            if (is_int($value) || is_float($value)) return Cell::fromValue($value, $style);
            return new StringCell(mb_substr((string) $value, 0, 32767), $style);
        }, $values));
    }
}
