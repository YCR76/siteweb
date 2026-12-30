<?php

require_once __DIR__ . '/admin/github.php';
require_once __DIR__ . '/adhesion-lib.php';

function ycr_adhesion_rediriger(string $page, array $params = [])
{
    $url = $page;
    if ($params) {
        $url .= '?' . http_build_query($params);
    }
    header('Location: ' . $url, true, 302);
    exit;
}

$intentId = trim((string) ($_GET['checkoutIntentId'] ?? ''));
$erreur = trim((string) ($_GET['erreur'] ?? ''));
$code = trim((string) ($_GET['code'] ?? ''));

if ($erreur !== '' || $intentId === '' || !preg_match('/^[0-9]{1,20}$/', $intentId)) {
    ycr_adhesion_rediriger('/le-club/adhesion-echec/');
}

$orderId = ycr_adhesion_intent_order_id($intentId);
if ($orderId === '') {
    ycr_adhesion_log('Retour HelloAsso sans commande associée', ['intent' => $intentId]);
    ycr_adhesion_rediriger('/le-club/adhesion-echec/');
}

$order = ycr_adhesion_order_charger($orderId);
if ($order === null) {
    ycr_adhesion_rediriger('/le-club/adhesion-echec/');
}
$ref = (string) ($order['ref'] ?? '');

if (($order['status'] ?? '') === 'paid' && !empty($order['email_sent_at']) && !empty($order['buyer_email_sent_at'])) {
    ycr_adhesion_rediriger('/le-club/adhesion-confirmee/', ['ref' => $ref]);
}

try {
    $intent = ycr_adhesion_helloasso_intent($intentId);
    if (!$intent) {
        ycr_adhesion_rediriger('/le-club/adhesion-en-attente/', ['ref' => $ref]);
    }
    $resultat = ycr_adhesion_finaliser($orderId, $intent);
    if (!empty($resultat['paye']) && !empty($resultat['email_sent'])) {
        ycr_adhesion_rediriger('/le-club/adhesion-confirmee/', ['ref' => $ref]);
    }
    if (!empty($resultat['paye']) || $code === 'succeeded') {
        ycr_adhesion_rediriger('/le-club/adhesion-en-attente/', ['ref' => $ref]);
    }
    ycr_adhesion_rediriger('/le-club/adhesion-echec/', ['ref' => $ref]);
} catch (Throwable $e) {
    ycr_adhesion_log('Erreur retour HelloAsso', [
        'order' => $orderId,
        'intent' => $intentId,
        'erreur' => $e->getMessage(),
    ]);
    ycr_adhesion_rediriger('/le-club/adhesion-en-attente/', ['ref' => $ref]);
}
