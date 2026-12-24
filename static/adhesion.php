<?php

require_once __DIR__ . '/admin/github.php';
require_once __DIR__ . '/adhesion-lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function ycr_adhesion_reponse(int $statut, array $donnees)
{
    http_response_code($statut);
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ycr_adhesion_reponse(405, ['ok' => false, 'message' => 'Méthode non autorisée.']);
}

if (!empty($_POST['bot-champ'])) {
    ycr_adhesion_reponse(400, ['ok' => false, 'message' => 'Requête invalide.']);
}

$config = ycr_admin_config();
$secretRecaptcha = trim((string) ($config['recaptcha_secret_key'] ?? ''));
if ($secretRecaptcha === '') {
    ycr_adhesion_reponse(500, ['ok' => false, 'message' => 'Le service anti-robot n\'est pas configuré.']);
}
if (!ycr_adhesion_recaptcha_valide($secretRecaptcha)) {
    ycr_adhesion_reponse(400, ['ok' => false, 'message' => 'Vérification anti-robot échouée. Merci de réessayer.']);
}

$donneesBrutes = $_POST['donnees'] ?? '';
$donnees = json_decode((string) $donneesBrutes, true);
if (!is_array($donnees)) {
    ycr_adhesion_reponse(400, ['ok' => false, 'message' => 'Formulaire illisible.']);
}

$annee = ycr_adhesion_annee();
$erreurs = [];

$payeur = ycr_adhesion_normaliser_payeur(is_array($donnees['payer'] ?? null) ? $donnees['payer'] : [], $erreurs);
$donCents = ycr_adhesion_normaliser_don($donnees['donation_cents'] ?? 0, $erreurs);

$participantsBruts = $donnees['participants'] ?? null;
if (!is_array($participantsBruts) || count($participantsBruts) < 1 || count($participantsBruts) > 12) {
    $erreurs[] = 'Le panier doit contenir entre 1 et 12 participants.';
    $participantsBruts = is_array($participantsBruts) ? array_slice($participantsBruts, 0, 12) : [];
}

$participants = [];
$signatures = [];
foreach (array_values($participantsBruts) as $i => $brut) {
    if (!is_array($brut)) {
        $erreurs[] = 'Participant ' . ($i + 1) . ' : données invalides.';
        continue;
    }
    $participants[$i] = ycr_adhesion_normaliser_participant($brut, $i, $annee, $erreurs);
    $signatures[$i] = (string) ($brut['signature'] ?? '');
    try {
        ycr_adhesion_decoder_signature($signatures[$i]);
    } catch (YcrAdhesionErreur $e) {
        $erreurs[] = 'Participant ' . ($i + 1) . ' : signature manuscrite obligatoire.';
    }
}

if ($erreurs) {
    ycr_adhesion_reponse(400, ['ok' => false, 'message' => $erreurs[0], 'erreurs' => $erreurs]);
}

$pricing = ycr_adhesion_calculer_panier($participants, $annee, $donCents);
if ((int) $pricing['total_cents'] - (int) $pricing['don_cents'] <= 0) {
    ycr_adhesion_reponse(400, ['ok' => false, 'message' => 'Votre panier est vide : ajoutez au moins une licence, une cotisation ou une prestation.']);
}

$modePaiement = strtolower(trim((string) ($donnees['payment_mode'] ?? 'full')));
try {
    $planPaiement = ycr_adhesion_plan_paiement((int) $pricing['total_cents'], $modePaiement);
} catch (YcrAdhesionErreur $e) {
    ycr_adhesion_reponse(400, ['ok' => false, 'message' => $e->getMessage()]);
}

$orderId = bin2hex(random_bytes(16));
$orderDir = ycr_adhesion_order_dir($orderId);
$dossierCree = false;
$paiementInitie = false;

try {
    if (!@mkdir($orderDir, 0700, true) && !is_dir($orderDir)) {
        throw new YcrAdhesionErreur('Impossible de préparer le dossier de la commande.');
    }
    $dossierCree = true;

    foreach ($participants as $i => &$participant) {
        $participant['signature_file'] = ycr_adhesion_enregistrer_signature($orderDir, $i, $signatures[$i]);
        $fichier = $_FILES['document_' . $i] ?? null;
        if (!is_array($fichier)) {
            throw new YcrAdhesionErreur('Certificat médical ou questionnaire santé obligatoire pour le participant ' . ($i + 1) . '.');
        }
        $participant['document'] = ycr_adhesion_enregistrer_document($fichier, $orderDir, $i);
    }
    unset($participant);

    $order = [
        'id' => $orderId,
        'ref' => 'YCR-' . $annee . '-' . strtoupper(substr($orderId, 0, 6)),
        'created_at' => date('c'),
        'year' => $annee,
        'status' => 'draft',
        'payer' => $payeur,
        'participants' => array_values($participants),
        'pricing' => $pricing,
        'payment_mode' => $planPaiement['mode'],
        'payment_plan' => $planPaiement,
        'helloasso' => [],
    ];
    ycr_adhesion_order_sauver($order);

    $checkout = ycr_adhesion_helloasso_creer_checkout($order, $pricing);
    $order['status'] = 'pending';
    $order['helloasso'] = [
        'checkout_intent_id' => $checkout['intent_id'],
        'redirect_url' => $checkout['redirect_url'],
        'created_at' => date('c'),
    ];
    ycr_adhesion_order_sauver($order);
    ycr_adhesion_intent_sauver($checkout['intent_id'], $orderId);
    $paiementInitie = true;

    ycr_adhesion_reponse(200, [
        'ok' => true,
        'redirectUrl' => $checkout['redirect_url'],
        'ref' => $order['ref'],
    ]);
} catch (YcrAdhesionErreur $e) {
    if ($dossierCree && !$paiementInitie) {
        ycr_adhesion_supprimer_dossier($orderDir);
    }
    ycr_adhesion_log('Échec initialisation adhésion', [
        'order' => $orderId,
        'erreur' => $e->getMessage(),
    ]);
    ycr_adhesion_reponse(400, ['ok' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($dossierCree && !$paiementInitie) {
        ycr_adhesion_supprimer_dossier($orderDir);
    }
    ycr_adhesion_log('Erreur interne adhésion', [
        'order' => $orderId,
        'erreur' => $e->getMessage(),
    ]);
    ycr_adhesion_reponse(500, ['ok' => false, 'message' => 'Une erreur est survenue. Merci de réessayer ou de contacter le secrétariat.']);
}
