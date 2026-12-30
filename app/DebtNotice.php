<?php
declare(strict_types=1);
require_once __DIR__.'/BotAccounts.php';

final class DebtNotice
{
    public const TOKEN = '{{facturas_vencidas}}';

    public static function preset(array $brand): string
    {
        $html = file_get_contents(__DIR__.'/aviso-de-deuda.html');
        $values = [];
        foreach (['web','domicilio','facebook','instagram','whatsapp'] as $key) {
            $value = trim((string)($brand[$key] ?? ''));
            if ($key === 'web' && !$value) throw new RuntimeException('Configurá la web en la plantilla de facturas de la sucursal.');
            if (!$value && in_array($key, ['facebook','instagram','whatsapp'], true)) {
                $html = preg_replace('~<td [^>]*>\s*<a href="[^"]*{{'.$key.'}}.*?</a>\s*</td>~s', '', $html);
            }
            $values['{{'.$key.'}}'] = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        return strtr($html, $values);
    }

    public static function startDate(?string $value = null): string
    {
        $today = new DateTimeImmutable('today');
        if ($value === null) {
            $start = $today->modify('-1 year');
            // El 29 de febrero se toma el último día de febrero del año anterior.
            if ($start->format('m') !== $today->format('m')) $start = $start->modify('-1 day');
            return $start->format('Y-m-d');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value || $date >= $today || $value < '1753-01-01')
            throw new InvalidArgumentException('Elegí una fecha de inicio válida anterior a hoy.');
        return $value;
    }

    public static function subscribers(int $branch, ?string $from = null): array
    {
        $from = self::startDate($from);
        $stmt = BranchRepository::pdo($branch)->prepare("SELECT DISTINCT RTRIM(IdCliente) AS oid
            FROM FacturasTel WHERE Estado='I' AND Autorizada=1
            AND V1_FechaVto >= CONVERT(date,?,112) AND V1_FechaVto < CONVERT(date,?,112)
            AND IdCliente IS NOT NULL AND RTRIM(IdCliente) <> ''");
        $stmt->execute([str_replace('-', '', $from), date('Ymd')]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $rows = [];
        // Evitar la materialización XML de selecciones grandes y acotar la memoria por lote.
        foreach (array_chunk($ids, 500) as $chunk) {
            $clients = ClientRepository::findByOids($chunk);
            foreach (self::select($clients, $branch, $from) as $client) {
                $id = $client['oid'];
                $rows[$id] = array_intersect_key($client, array_flip(['oid','codigo_cliente','razon_social','email','telefono_movil']))
                    + ['lines'=>$client['debt_lines'], 'total'=>array_sum(array_column($client['debt_items'], 2))];
            }
        }
        uasort($rows, static fn($a,$b) => strnatcasecmp($a['razon_social'], $b['razon_social']));
        return ['rows'=>array_values($rows), 'omitted'=>count($ids)-count($rows)];
    }

    public static function preview(array $review, string $oid): array
    {
        $result = ['html'=>'', 'subject'=>'', 'email'=>'', 'whatsapp'=>null];
        foreach ($review['email_rows'] as $row) {
            if ((string)$row['oid'] !== $oid) continue;
            $template = json_decode($review['snapshot'], true, 512, JSON_THROW_ON_ERROR);
            $row['url_baja'] = '#';
            $result['html'] = MailerService::renderCampaignHtml($template['html_body'], $row);
            $result['subject'] = MailerService::render($template['subject'], $row);
            $result['email'] = $row['email'];
            break;
        }
        foreach ($review['phone_rows'] as $row) {
            if ((string)$row['oid'] !== $oid) continue;
            $template = json_decode($review['wa_snapshot'], true, 512, JSON_THROW_ON_ERROR);
            $result['whatsapp'] = WhatsAppBusinessService::templatePreview(Settings::whatsapp(), $template, $row);
            break;
        }
        return $result;
    }

    public static function select(array $rows, int $branch, ?string $from = null): array
    {
        $result = [];
        $pdo = BranchRepository::pdo($branch);
        foreach (array_chunk($rows, 1000) as $chunk) {
            $ids = array_map(static fn($r) => trim((string)$r['oid']), $chunk);
            if (in_array('', $ids, true)) throw new RuntimeException('Cliente sin identificador.');
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $invoices = $plans = [];
            // Solo los convenios activos necesitan verificar referencias a facturas pagadas.
            $st = $pdo->prepare("SELECT RTRIM(IdCliente) client, Id id, RTRIM(Estado) status, Autorizada authorized,
                CONVERT(char(10),FEmision,23) issued, RTRIM(NroLegal) number,
                CONVERT(char(10),V1_FechaVto,23) due, CONVERT(char(10),V2_FechaVto,23) second,
                V1_M_Final firstAmount,V2_M_Final secondAmount,CONVERT(char(10),FPago,23) paid
                FROM FacturasTel f WHERE IdCliente IN ($marks) AND
                    (f.Estado IN ('I','C') OR (f.Estado='P' AND EXISTS (
                        SELECT 1 FROM GMS_Convenios c
                        WHERE c.IdCliente = f.IdCliente COLLATE Modern_Spanish_CI_AS AND c.Estado=2
                    )))
                ORDER BY V1_FechaVto,Id");
            $st->execute($ids);
            while ($f = $st->fetch(PDO::FETCH_ASSOC)) $invoices[trim($f['client'])][] = $f;
            $st = $pdo->prepare("SELECT RTRIM(c.IdCliente) client,c.IdCnvP id,c.Estado status,c.NCuotas expected,c.NFacts originals,
                c.StrFacts ids,q.NCuota n,q.Estado state,q.Monto amount,q.FactsAfectadas affected,
                CONVERT(char(10),q.Vencimiento,23) due,CONVERT(char(10),q.FPago,23) paid
                FROM GMS_Convenios c LEFT JOIN GMS_CuotasCnvP q ON q.IdCnvP=c.IdCnvP
                WHERE c.IdCliente IN ($marks) AND c.Estado IN (1,2,3,4)");
            $st->execute($ids);
            while ($q = $st->fetch(PDO::FETCH_ASSOC)) $plans[trim($q['client'])][] = $q;
            foreach ($chunk as $i => $row) {
                $id = $ids[$i];
                $items = self::items($invoices[$id] ?? [], $plans[$id] ?? [], date('Y-m-d'), $from);
                if (!$items) continue;
                if ($from !== null) $row['debt_from'] = $from;
                $row['debt_items'] = $items;
                $lines = self::lines($items);
                $row['debt_lines'] = $lines;
                $result[] = $row;
            }
        }
        return $result;
    }

    public static function items(array $invoices, array $plans, string $today, ?string $from = null): array
    {
        $balance = BotAccounts::balance($invoices, $plans, $today);
        if ($balance['issues']) return [];
        $items = [];
        foreach ($invoices as $f) {
            if (empty($balance['details'][$f['id']]['late'])) continue;
            if ($from !== null && $f['due'] < $from) continue;
            $number = trim((string)$f['number']);
            if ($number === '' || preg_match('/[\x00-\x1f]/', $number)) return [];
            $due = implode('/', array_reverse(explode('-', $f['due'])));
            $amount = (int)round((float)$f['secondAmount'] * 100);
            $items[] = [$number, $due, $amount, (string)$f['id']];
        }
        return $items;
    }

    public static function lines(array $items): array
    {
        $lines = [];
        $total = 0;
        foreach ($items as [$number, $due, $amount]) {
            $lines[] = "Factura $number · Vto. $due · ".BotAccounts::money($amount);
            $total += $amount;
        }
        if ($lines) $lines[] = 'Total de facturas vencidas '.BotAccounts::money($total);
        return $lines;
    }

    public const SAMPLE = [
        ['0001-00012345', '10/10/2026', 1500000],
        ['0001-00013456', '10/11/2026', 1750000],
        ['0001-00014567', '10/12/2026', 1800000],
    ];

    public static function table(array $items): string
    {
        $html = '<table class="debt" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:separate;border:1px solid #fcd6d6;border-radius:12px;overflow:hidden;font-size:14px;color:#1a2e44;background:#fff5f5">
            <thead><tr bgcolor="#ffe4e8" style="color:#1b4da0">
            <th scope="col" align="left" style="padding:12px 6px">Factura</th>
            <th scope="col" align="center" style="padding:12px 3px">Vencimiento</th>
            <th scope="col" align="right" style="padding:12px 6px">Importe</th>
            </tr></thead><tbody>';
        $total = 0;
        foreach ($items as $index => [$number, $due, $amount]) {
            $total += $amount;
            $label = htmlspecialchars($number, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if (!empty($items[$index][4])) {
                $link = htmlspecialchars($items[$index][4], ENT_QUOTES, 'UTF-8');
                $label = '<a style="color:#1b4da0;font-weight:700" href="'.$link.'">'.$label.'<br>Descargar</a>';
            }
            $html .= '<tr><td style="padding:14px 6px;border-bottom:1px solid #dce5ea;overflow-wrap:anywhere">'.$label.'</td>
                <td align="center" style="padding:14px 3px;border-bottom:1px solid #dce5ea">'.htmlspecialchars($due).'</td>
                <td align="right" style="padding:14px 6px;border-bottom:1px solid #dce5ea">'.BotAccounts::money($amount).'</td></tr>';
        }
        return $html.'</tbody><tfoot><tr bgcolor="#e11d48" style="color:#ffffff">
            <th colspan="2" scope="row" align="left" style="padding:16px 8px">Total vencido</th>
            <td align="right" style="padding:16px 6px;font-size:17px;font-weight:bold">'.BotAccounts::money($total).'</td>
            </tr></tfoot></table>';
    }

    public static function verify(array $context, int $branch): void
    {
        if (!isset($context['debt_lines'])) return;
        $current = self::select([$context], $branch, $context['debt_from'] ?? null);
        if (($current[0]['debt_lines'] ?? null) !== $context['debt_lines']
            || (isset($context['debt_items'][0][3]) && array_column($context['debt_items'], 3) !== array_column($current[0]['debt_items'], 3)))
            throw new RuntimeException('La deuda cambió desde la revisión. Prepará un nuevo aviso.');
    }
}
