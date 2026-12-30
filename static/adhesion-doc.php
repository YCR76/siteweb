<?php

require_once __DIR__ . '/admin/github.php';
require_once __DIR__ . '/adhesion-lib.php';

function ycr_adhesion_doc_erreur(int $statut, string $message)
{
    http_response_code($statut);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $message;
    exit;
}

$orderId = (string) ($_GET['o'] ?? '');
$indexBrut = (string) ($_GET['i'] ?? '');
$expirationBrute = (string) ($_GET['e'] ?? '');
$token = (string) ($_GET['t'] ?? '');
$slot = (string) ($_GET['type'] ?? 'document');

if (!preg_match('/^[a-f0-9]{32}$/', $orderId)
    || !preg_match('/^[0-9]{1,2}$/', $indexBrut)
    || !preg_match('/^[0-9]{1,12}$/', $expirationBrute)
    || !preg_match('/^[a-f0-9]{64}$/', $token)
    || !isset(ycr_adhesion_document_slots()[$slot])) {
    ycr_adhesion_doc_erreur(404, 'Document introuvable.');
}

$index = (int) $indexBrut;
$expiration = (int) $expirationBrute;
if ($expiration < time()) {
    ycr_adhesion_doc_erreur(403, 'Ce lien privé a expiré. Merci de contacter le secrétariat du club.');
}

$attendu = ycr_adhesion_signer_document($orderId, $index, $expiration, $slot);
if (!hash_equals($attendu, $token)) {
    ycr_adhesion_doc_erreur(404, 'Document introuvable.');
}

$order = ycr_adhesion_order_charger($orderId);
if ($order === null || !isset($order['participants'][$index]) || !is_array($order['participants'][$index])) {
    ycr_adhesion_doc_erreur(404, 'Document introuvable.');
}
$participant = $order['participants'][$index];
$document = ycr_adhesion_document_du_participant($participant, $slot);
if ($document === null) {
    ycr_adhesion_doc_erreur(404, 'Document introuvable.');
}
$relatif = (string) $document['file'];
if (strpos($relatif, '..') !== false || strpos($relatif, 'docs/') !== 0) {
    ycr_adhesion_doc_erreur(404, 'Document introuvable.');
}
$chemin = ycr_adhesion_order_dir($orderId) . '/' . $relatif;
if (!is_file($chemin)) {
    ycr_adhesion_doc_erreur(404, 'Document introuvable.');
}

$mime = (string) ($document['mime'] ?? 'application/octet-stream');
$extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
if (!isset($extensions[$mime])) {
    ycr_adhesion_doc_erreur(404, 'Document introuvable.');
}
$slotsDocuments = ycr_adhesion_document_slots();
$nomBase = $slotsDocuments[$slot]['prefix'] . '-' . ($index + 1) . '-' . (string) ($order['ref'] ?? 'ycr') . '.' . $extensions[$mime];
$nomBase = preg_replace('/[^A-Za-z0-9._-]/', '-', $nomBase);

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($chemin));
header('Content-Disposition: attachment; filename="' . $nomBase . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($chemin);
exit;
