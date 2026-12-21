<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

// Convert only the displayed values submitted by this session. No database lookup.
verify_csrf();
$rows = json_decode((string) ($_POST['rows'] ?? ''), true, 4);
if (!is_array($rows) || !array_is_list($rows) || count($rows) < 2 || count($rows) > 50001) {
    http_response_code(422);
    exit('La grilla debe contener entre 1 y 50.000 filas.');
}
$columns = is_array($rows[0]) ? count($rows[0]) : 0;
foreach ($rows as $row) {
    if (!$columns || $columns > 100 || !is_array($row) || !array_is_list($row)
        || count($row) !== $columns || count(array_filter($row, 'is_string')) !== $columns) {
        http_response_code(422);
        exit('Formato de grilla inválido.');
    }
}
$headers = array_shift($rows);
XlsxExport::download('grilla', $headers, $rows);
