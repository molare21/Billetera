<?php
declare(strict_types=1);
// No persistir textos originales ni inferir importes ambiguos.
function aldiaParseBankAlert(string $subject, string $body, string $bank, string $day): ?array {
    $text = preg_replace('/\s+/u', ' ', $subject . ' ' . $body);
    if ($text === null || strlen($text) > 30000) return null;
    if(preg_match('/(?:\b(?:USD|EUR|GBP|MXN|ARS|BRL|PEN|d[oó]lares|euros)\b|US\$|€|£)/iu',$text)) return null;
    if (preg_match('/\b(rechazad[oa]|declinad[oa]|fallid[oa]|revers[oa]|anulad[oa]|devoluci[oó]n|intento|recordatorio|saldo|transferencia|cuota|pago de tarjeta)\b/iu', $text)) return null;
    $expense = preg_match('/\b(compra|consumo)\b/iu', $text);
    $income = preg_match('/\b(dep[oó]sito|abono recibido|consignaci[oó]n)\b/iu', $text);
    if ((bool)$expense === (bool)$income) return null;
    // MVP: solo montos COP inequívocos. No acepta decimales distintos de ,00.
    preg_match_all('/(?:\bCOP\s*\$?\s*|\$\s*)((?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d{2})?)(?![\d.,])/u', $text, $matches);
    if (count($matches[1]) !== 1) return null;
    $raw=$matches[1][0];
    if (str_contains($raw, ',') && !str_ends_with($raw, ',00')) return null;
    $amount=(int)str_replace('.', '', explode(',', $raw)[0]);
    if ($amount <= 0 || $amount > 1000000000) return null;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) return null;
    return ['bank'=>$bank,'type'=>$expense?'expense':'income','amount'=>$amount,'currency'=>'COP','date'=>$day,
        'description'=>$expense?'Compra bancaria':'Abono bancario','category'=>'Sin categoría'];
}
