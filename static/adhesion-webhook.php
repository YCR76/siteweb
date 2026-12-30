<?php

require_once __DIR__ . '/admin/github.php';
require_once __DIR__ . '/adhesion-lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function ycr_adhesion_webhook_reponse(int $statut, array $donnees = [])
{
    http_response_code($statut);
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ycr_adhesion_webhook_reponse(405, ['ok' => false]);
}

$brut = (string) file_get_contents('php://input');
$config = ycr_adhesion_config();

$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$ipsAutorisees = $config['helloasso_allowed_ips'] ?? ['51.138.206.200', '4.233.135.234'];
if (!is_array($ipsAutorisees)) {
    $ipsAutorisees = [$ipsAutorisees];
}
$origineOk = in_array($ip, array_map('strval', $ipsAutorisees), true);

$cleSignature = trim((string) ($config['helloasso_notification_signature_key'] ?? ''));
if (!$origineOk && $cleSignature !== '') {
    $signatureRecue = (string) ($_SERVER['HTTP_X_HA_SIGNATURE'] ?? '');
    if ($signatureRecue !== '') {
        $signatureCalculee = hash_hmac('sha256', $brut, $cleSignature);
        $origineOk = hash_equals($signatureCalculee, strtolower($signatureRecue));
    }
}
if (!$origineOk) {
    ycr_adhesion_log('Notification HelloAsso refusée', ['ip' => $ip]);
    ycr_adhesion_webhook_reponse(403, ['ok' => false]);
}

$donnees = json_decode($brut, true);
if (!is_array($donnees)) {
    ycr_adhesion_webhook_reponse(400, ['ok' => false]);
}

$candidatsOrder = [];
$candidatsIntent = [];
$parcourir = function ($valeur, string $cle = '') use (&$parcourir, &$candidatsOrder, &$candidatsIntent) {
    if (is_array($valeur)) {
        foreach ($valeur as $k => $v) {
            $parcourir($v, is_string($k) ? $k : '');
        }
        return;
    }
    if (!is_scalar($valeur)) {
        return;
    }
    $texte = (string) $valeur;
    if (preg_match('/^(orderId|order_id)$/i', $cle) && preg_match('/^[a-f0-9]{32}$/', $texte)) {
        $candidatsOrder[] = $texte;
    }
    if (preg_match('/intent.*id|checkout.*id/i', $cle) && preg_match('/^[0-9]{1,20}$/', $texte)) {
        $candidatsIntent[] = $texte;
    }
};
$parcourir($donnees);

$orderId = '';
foreach (array_unique($candidatsOrder) as $candidat) {
    if (is_file(ycr_adhesion_order_chemin($candidat))) {
        $orderId = $candidat;
        break;
    }
}
if ($orderId === '') {
    foreach (array_unique($candidatsIntent) as $intentCandidat) {
        $trouve = ycr_adhesion_intent_order_id($intentCandidat);
        if ($trouve !== '') {
            $orderId = $trouve;
            break;
        }
    }
}

if ($orderId === '') {
    ycr_adhesion_log('Notification HelloAsso sans commande identifiable', [
        'event' => (string) ($donnees['eventType'] ?? ''),
    ]);
    ycr_adhesion_webhook_reponse(200, ['ok' => true]);
}

$order = ycr_adhesion_order_charger($orderId);
if ($order === null) {
    ycr_adhesion_webhook_reponse(200, ['ok' => true]);
}

try {
    if (($order['status'] ?? '') === 'paid' && !empty($order['email_sent_at']) && !empty($order['buyer_email_sent_at'])) {
        ycr_adhesion_webhook_reponse(200, ['ok' => true]);
    }
    $intentId = (string) ($order['helloasso']['checkout_intent_id'] ?? '');
    if ($intentId === '') {
        ycr_adhesion_webhook_reponse(200, ['ok' => true]);
    }
    $intent = ycr_adhesion_helloasso_intent($intentId);
    if (!$intent) {
        ycr_adhesion_webhook_reponse(200, ['ok' => true]);
    }
    $resultat = ycr_adhesion_finaliser($orderId, $intent);
    if (!empty($resultat['paye']) && empty($resultat['email_sent'])) {
        ycr_adhesion_log('Paiement HelloAsso confirmé mais e-mails non envoyés', ['order' => $orderId]);
        ycr_adhesion_webhook_reponse(500, ['ok' => false]);
    }
    ycr_adhesion_webhook_reponse(200, ['ok' => true]);
} catch (Throwable $e) {
    ycr_adhesion_log('Erreur notification HelloAsso', [
        'order' => $orderId,
        'erreur' => $e->getMessage(),
    ]);
    ycr_adhesion_webhook_reponse(500, ['ok' => false]);
}
