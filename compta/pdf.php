<?php
/**
 * Export PDF d'une semaine clôturée (compta.export_pdf).
 * Nom du fichier : compta-bennys-JJ-MM-AAAA-au-JJ-MM-AAAA.pdf
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireAccess();
Permissions::require('compta.view');
Permissions::require('compta.export_pdf');

$week = Compta::week((int) ($_GET['semaine'] ?? 0));
if ($week === null) {
    render_message('Semaine introuvable', 'Cette semaine n\'existe pas.', 404, url('compta/'), 'Retour à la compta');
}
if (!Compta::isClosed($week)) {
    render_message('Semaine non clôturée', 'L\'export PDF est disponible une fois la semaine clôturée.', 409, url('compta/?semaine=' . (int) $week['id']), 'Retour à la semaine');
}

$pdf = ComptaPdf::build(Compta::compute($week));
$name = Compta::pdfName($week);
ActivityLog::record('compta.export_pdf', 'weeks', (int) $week['id'], null, null, 'Export PDF : ' . $name);

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
