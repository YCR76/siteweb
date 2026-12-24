<?php

require_once __DIR__ . '/admin/compat.php';
require_once __DIR__ . '/admin/github.php';
require_once __DIR__ . '/vendor/fpdf/fpdf.php';

class YcrAdhesionErreur extends RuntimeException
{
}

function ycr_adhesion_config(): array
{
    return ycr_admin_config();
}

function ycr_adhesion_storage_dir(): string
{
    $config = ycr_adhesion_config();
    $dir = trim((string) ($config['adhesion_storage_dir'] ?? ''));
    if ($dir === '') {
        $env = getenv('YCR_ADHESION_STORAGE');
        if ($env !== false && trim((string) $env) !== '') {
            $dir = trim((string) $env);
        }
    }
    if ($dir === '') {
        $dir = dirname(__DIR__) . '/ycr76-adhesions';
    }
    $dir = rtrim(str_replace('\\', '/', $dir), '/');
    foreach (['', '/orders', '/intents', '/cache', '/logs'] as $sous) {
        $chemin = $dir . $sous;
        if (!is_dir($chemin) && !@mkdir($chemin, 0700, true) && !is_dir($chemin)) {
            throw new YcrAdhesionErreur('Impossible de préparer le dossier de stockage des adhésions.');
        }
    }
    return $dir;
}

function ycr_adhesion_annee(): int
{
    $config = ycr_adhesion_config();
    $annee = (int) ($config['adhesion_annee'] ?? 0);
    return $annee > 2000 ? $annee : (int) date('Y');
}

function ycr_adhesion_site_url(): string
{
    $config = ycr_adhesion_config();
    $url = trim((string) ($config['site_url'] ?? 'https://www.ycr76.fr'));
    if ($url === '') {
        $url = 'https://www.ycr76.fr';
    }
    return rtrim($url, '/');
}

function ycr_adhesion_contact_email(): string
{
    $config = ycr_adhesion_config();
    $email = trim((string) ($config['adhesion_email'] ?? ($config['contact_email'] ?? 'contact@ycr76.fr')));
    return $email !== '' ? $email : 'contact@ycr76.fr';
}

function ycr_adhesion_log(string $message, array $contexte = [])
{
    try {
        $ligne = date('c') . ' ' . $message;
        if ($contexte) {
            $ligne .= ' ' . json_encode($contexte, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $ligne .= "\n";
        @file_put_contents(ycr_adhesion_storage_dir() . '/logs/adhesion.log', $ligne, FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        // Le journal ne doit jamais interrompre le parcours d'adhésion.
    }
}

function ycr_adhesion_tarifs_cents(): array
{
    return [
        'licence_adulte' => 7300,
        'licence_jeune' => 3350,
        'cotisation_individuelle' => 8000,
        'cotisation_familiale' => 20000,
        'ecole_individuelle' => 17000,
        'ecole_familiale' => 42500,
        'senior_semestre' => 4500,
    ];
}

function ycr_adhesion_eur(int $cents): string
{
    return number_format($cents / 100, 2, ',', ' ') . ' €';
}

function ycr_adhesion_texte($valeur, int $max = 255): string
{
    if (!is_scalar($valeur)) {
        return '';
    }
    $texte = trim((string) $valeur);
    $texte = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $texte);
    $texte = strip_tags((string) $texte);
    if (function_exists('mb_substr')) {
        return mb_substr($texte, 0, $max, 'UTF-8');
    }
    return substr($texte, 0, $max);
}

function ycr_adhesion_bool($valeur): bool
{
    if (is_bool($valeur)) {
        return $valeur;
    }
    if (is_numeric($valeur)) {
        return (int) $valeur === 1;
    }
    $v = strtolower(trim((string) $valeur));
    return in_array($v, ['1', 'true', 'oui', 'on', 'yes'], true);
}

function ycr_adhesion_date_valide(string $date): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
        return false;
    }
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

function ycr_adhesion_date_fr(string $date): string
{
    if (!ycr_adhesion_date_valide($date)) {
        return $date;
    }
    $morceaux = explode('-', $date);
    return $morceaux[2] . '/' . $morceaux[1] . '/' . $morceaux[0];
}

/**
 * Licence jeune : moins de 18 ans au 1er janvier de l'année concernée.
 */
function ycr_adhesion_est_jeune(string $dateNaissance, int $annee): bool
{
    if (!ycr_adhesion_date_valide($dateNaissance)) {
        return false;
    }
    $limite = sprintf('%04d-01-01', $annee - 18);
    return $dateNaissance > $limite;
}

function ycr_adhesion_date_naissance_iso(string $date): string
{
    $date = trim($date);
    if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $date, $m)) {
        $iso = sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
        return ycr_adhesion_date_valide($iso) ? $iso : '';
    }
    return ycr_adhesion_date_valide($date) ? $date : '';
}

function ycr_adhesion_libelle_licencie(string $valeur): string
{
    if ($valeur === 'oui') {
        return 'Oui (déjà licencié)';
    }
    if ($valeur === 'primo') {
        return 'Primo (première licence)';
    }
    return 'Non';
}

function ycr_adhesion_normaliser_participant(array $brut, int $index, int $annee, array &$erreurs): array
{
    $nom = ycr_adhesion_texte($brut['last_name'] ?? '', 100);
    $prenom = ycr_adhesion_texte($brut['first_name'] ?? '', 100);
    $naissance = ycr_adhesion_date_naissance_iso(ycr_adhesion_texte($brut['birthdate'] ?? '', 10));
    $licencie = strtolower(ycr_adhesion_texte($brut['licencie'] ?? '', 10));
    $numeroLicence = ycr_adhesion_texte($brut['numero_licence'] ?? '', 30);
    $navigue = ycr_adhesion_bool($brut['navigue'] ?? false);
    $ecole = $navigue && ycr_adhesion_bool($brut['ecole_voile'] ?? false);
    $senior1 = $navigue && ycr_adhesion_bool($brut['senior_semestre_1'] ?? false);
    $senior2 = $navigue && ycr_adhesion_bool($brut['senior_semestre_2'] ?? false);
    $adresse = ycr_adhesion_texte($brut['adresse'] ?? '', 200);
    $cp = ycr_adhesion_texte($brut['code_postal'] ?? '', 12);
    $ville = ycr_adhesion_texte($brut['ville'] ?? '', 100);
    $telephone = ycr_adhesion_texte($brut['telephone'] ?? '', 30);
    $email = ycr_adhesion_texte($brut['email'] ?? '', 190);
    $urgenceNom = ycr_adhesion_texte($brut['urgence_nom'] ?? '', 100);
    $urgencePrenom = ycr_adhesion_texte($brut['urgence_prenom'] ?? '', 100);
    $urgenceTel = ycr_adhesion_texte($brut['urgence_tel'] ?? '', 30);
    $respNom = ycr_adhesion_texte($brut['responsable_nom'] ?? '', 100);
    $respPrenom = ycr_adhesion_texte($brut['responsable_prenom'] ?? '', 100);
    $droitImage = ycr_adhesion_bool($brut['droit_image'] ?? false);

    $prefixe = 'Participant ' . ($index + 1) . ' : ';
    if ($nom === '') {
        $erreurs[] = $prefixe . 'nom obligatoire.';
    }
    if ($prenom === '') {
        $erreurs[] = $prefixe . 'prénom obligatoire.';
    }
    $dateValide = $naissance !== '';
    if (!$dateValide) {
        $erreurs[] = $prefixe . 'date de naissance invalide.';
    } else {
        $ts = strtotime($naissance . ' 00:00:00');
        if ($ts === false || $naissance > date('Y-m-d') || (int) substr($naissance, 0, 4) < 1900) {
            $dateValide = false;
            $erreurs[] = $prefixe . 'date de naissance invalide.';
        }
    }
    if (!in_array($licencie, ['oui', 'non', 'primo'], true)) {
        $erreurs[] = $prefixe . 'réponse « déjà licencié » obligatoire.';
    }
    if ($adresse === '') {
        $erreurs[] = $prefixe . 'adresse obligatoire.';
    }
    if ($cp === '') {
        $erreurs[] = $prefixe . 'code postal obligatoire.';
    }
    if ($ville === '') {
        $erreurs[] = $prefixe . 'ville obligatoire.';
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $erreurs[] = $prefixe . 'adresse e-mail invalide.';
    }

    $mineur = $dateValide && ycr_adhesion_est_jeune($naissance, $annee);
    $majeur = $dateValide && !$mineur;
    if ($majeur && $telephone === '') {
        $erreurs[] = $prefixe . 'téléphone obligatoire.';
    }
    if ($majeur && $email === '') {
        $erreurs[] = $prefixe . 'adresse e-mail obligatoire.';
    }
    if ($mineur) {
        if ($urgenceNom === '' || $urgencePrenom === '') {
            $erreurs[] = $prefixe . 'personne à contacter en cas d\'urgence obligatoire pour un mineur.';
        }
        if ($urgenceTel === '') {
            $erreurs[] = $prefixe . 'téléphone de la personne à contacter en cas d\'urgence obligatoire pour un mineur.';
        }
        if ($respNom === '' || $respPrenom === '') {
            $erreurs[] = $prefixe . 'nom et prénom du responsable légal obligatoires pour un mineur.';
        }
    }

    return [
        'first_name' => $prenom,
        'last_name' => $nom,
        'birthdate' => $naissance,
        'licencie' => $licencie,
        'numero_licence' => $numeroLicence,
        'navigue' => $navigue,
        'ecole_voile' => $ecole,
        'senior_semestre_1' => $senior1,
        'senior_semestre_2' => $senior2,
        'adresse' => $adresse,
        'code_postal' => $cp,
        'ville' => $ville,
        'telephone' => $telephone,
        'email' => $email,
        'urgence_nom' => $urgenceNom,
        'urgence_prenom' => $urgencePrenom,
        'urgence_tel' => $urgenceTel,
        'responsable_nom' => $mineur ? $respNom : '',
        'responsable_prenom' => $mineur ? $respPrenom : '',
        'mineur' => $mineur,
        'droit_image' => $droitImage,
    ];
}

function ycr_adhesion_normaliser_payeur(array $brut, array &$erreurs): array
{
    $prenom = ycr_adhesion_texte($brut['first_name'] ?? '', 100);
    $nom = ycr_adhesion_texte($brut['last_name'] ?? '', 100);
    $email = ycr_adhesion_texte($brut['email'] ?? '', 190);
    $telephone = ycr_adhesion_texte($brut['phone'] ?? '', 30);

    if ($prenom === '') {
        $erreurs[] = 'Payeur : prénom obligatoire.';
    }
    if ($nom === '') {
        $erreurs[] = 'Payeur : nom obligatoire.';
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $erreurs[] = 'Payeur : adresse e-mail invalide.';
    }

    return [
        'first_name' => $prenom,
        'last_name' => $nom,
        'email' => $email,
        'phone' => $telephone,
    ];
}

/**
 * Valide et convertit un don facultatif exprimé en centimes.
 */
function ycr_adhesion_normaliser_don($valeur, array &$erreurs): int
{
    if ($valeur === null || $valeur === '' || $valeur === 0 || $valeur === '0') {
        return 0;
    }
    if (!is_numeric($valeur)) {
        $erreurs[] = 'Montant du don invalide.';
        return 0;
    }
    $flottant = (float) $valeur;
    if ($flottant < 0 || $flottant > 500000 || floor($flottant) !== $flottant) {
        $erreurs[] = 'Le don doit être un montant compris entre 0 et 5 000 €.';
        return 0;
    }
    return (int) $flottant;
}

/**
 * Calcule le panier complet (montants en centimes) à partir des participants normalisés.
 */
function ycr_adhesion_calculer_panier(array $participants, int $annee, int $donCents = 0): array
{
    $t = ycr_adhesion_tarifs_cents();
    $navigants = 0;
    $ecoliens = 0;
    foreach ($participants as $p) {
        if (!empty($p['navigue'])) {
            $navigants++;
            if (!empty($p['ecole_voile'])) {
                $ecoliens++;
            }
        }
    }
    $familleCotisation = $navigants >= 3;
    $familleEcole = $ecoliens >= 3;
    $lignes = [];

    foreach ($participants as $i => $p) {
        $nomComplet = trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''));
        $jeune = ycr_adhesion_est_jeune((string) ($p['birthdate'] ?? ''), $annee);

        if (($p['licencie'] ?? '') === 'non') {
            $lignes[] = [
                'type' => 'licence',
                'participant' => $i,
                'libelle' => ($jeune ? 'Licence annuelle jeune' : 'Licence annuelle adulte') . ($nomComplet !== '' ? ' — ' . $nomComplet : ''),
                'montant_cents' => $jeune ? $t['licence_jeune'] : $t['licence_adulte'],
            ];
        }

        if (!empty($p['navigue'])) {
            if (!$familleCotisation) {
                $lignes[] = [
                    'type' => 'cotisation',
                    'participant' => $i,
                    'libelle' => 'Cotisation individuelle voile' . ($nomComplet !== '' ? ' — ' . $nomComplet : ''),
                    'montant_cents' => $t['cotisation_individuelle'],
                ];
            }
            if (!empty($p['ecole_voile']) && !$familleEcole) {
                $lignes[] = [
                    'type' => 'ecole',
                    'participant' => $i,
                    'libelle' => 'École de voile — prestation annuelle' . ($nomComplet !== '' ? ' — ' . $nomComplet : ''),
                    'montant_cents' => $t['ecole_individuelle'],
                ];
            }
            $semestres = [];
            if (!empty($p['senior_semestre_1'])) {
                $semestres[] = '1er semestre';
            }
            if (!empty($p['senior_semestre_2'])) {
                $semestres[] = '2nd semestre';
            }
            if ($semestres) {
                $lignes[] = [
                    'type' => 'senior',
                    'participant' => $i,
                    'libelle' => 'Voile sénior — ' . implode(' et ', $semestres) . ($nomComplet !== '' ? ' — ' . $nomComplet : ''),
                    'montant_cents' => $t['senior_semestre'] * count($semestres),
                ];
            }
        }
    }

    if ($familleCotisation) {
        $lignes[] = [
            'type' => 'cotisation_familiale',
            'participant' => null,
            'libelle' => 'Cotisation familiale voile (3 personnes ou plus)',
            'montant_cents' => $t['cotisation_familiale'],
        ];
    }
    if ($familleEcole) {
        $lignes[] = [
            'type' => 'ecole_familiale',
            'participant' => null,
            'libelle' => 'École de voile — prestation familiale (3 personnes ou plus)',
            'montant_cents' => $t['ecole_familiale'],
        ];
    }
    if ($donCents > 0) {
        $lignes[] = [
            'type' => 'don',
            'participant' => null,
            'libelle' => 'Don supplémentaire au club',
            'montant_cents' => $donCents,
        ];
    }

    $total = 0;
    $sousTotaux = [];
    foreach ($lignes as $ligne) {
        $total += (int) $ligne['montant_cents'];
        $type = $ligne['type'];
        if (!isset($sousTotaux[$type])) {
            $sousTotaux[$type] = 0;
        }
        $sousTotaux[$type] += (int) $ligne['montant_cents'];
    }

    return [
        'lignes' => $lignes,
        'total_cents' => $total,
        'famille_cotisation' => $familleCotisation,
        'famille_ecole' => $familleEcole,
        'navigants' => $navigants,
        'ecoliens' => $ecoliens,
        'don_cents' => $donCents > 0 ? $donCents : 0,
        'sous_totaux' => $sousTotaux,
    ];
}

function ycr_adhesion_date_echeance(DateTimeImmutable $depart, int $mois): string
{
    $fuseau = new DateTimeZone('Europe/Paris');
    $depart = $depart->setTimezone($fuseau);
    $cible = $depart->modify('first day of this month')->modify('+' . max(1, $mois) . ' months');
    $jour = min((int) $depart->format('j'), 27);
    return $cible->setDate((int) $cible->format('Y'), (int) $cible->format('n'), $jour)->format('Y-m-d');
}

function ycr_adhesion_plan_paiement(int $totalCents, string $mode = 'full', ?DateTimeImmutable $date = null): array
{
    $mode = strtolower(trim($mode));
    if (!in_array($mode, ['full', '3x'], true)) {
        throw new YcrAdhesionErreur('Modalité de règlement invalide.');
    }
    if ($totalCents <= 0) {
        throw new YcrAdhesionErreur('Le montant à régler doit être supérieur à zéro.');
    }
    $fuseau = new DateTimeZone('Europe/Paris');
    $depart = $date !== null ? $date->setTimezone($fuseau) : new DateTimeImmutable('now', $fuseau);
    if ($mode === 'full') {
        return [
            'mode' => 'full',
            'initial_cents' => $totalCents,
            'initial_date' => $depart->format('Y-m-d'),
            'terms' => [],
        ];
    }
    if ($totalCents < 3000) {
        throw new YcrAdhesionErreur('Le paiement en 3 fois est disponible à partir de 30 €.');
    }

    $base = intdiv($totalCents, 3);
    $reste = $totalCents - ($base * 3);
    $montants = [$base, $base, $base];
    for ($i = 0; $i < $reste; $i++) {
        $montants[$i]++;
    }

    return [
        'mode' => '3x',
        'initial_cents' => $montants[0],
        'initial_date' => $depart->format('Y-m-d'),
        'terms' => [
            ['amount_cents' => $montants[1], 'date' => ycr_adhesion_date_echeance($depart, 1)],
            ['amount_cents' => $montants[2], 'date' => ycr_adhesion_date_echeance($depart, 2)],
        ],
    ];
}

function ycr_adhesion_plan_commande(array $order): array
{
    $total = (int) ($order['pricing']['total_cents'] ?? 0);
    if (isset($order['payment_plan']) && is_array($order['payment_plan'])) {
        return $order['payment_plan'];
    }
    return ycr_adhesion_plan_paiement($total, (string) ($order['payment_mode'] ?? 'full'));
}

function ycr_adhesion_order_dir(string $orderId): string
{
    if (!preg_match('/^[a-f0-9]{32}$/', $orderId)) {
        throw new YcrAdhesionErreur('Référence de commande invalide.');
    }
    return ycr_adhesion_storage_dir() . '/orders/' . $orderId;
}

function ycr_adhesion_order_chemin(string $orderId): string
{
    return ycr_adhesion_order_dir($orderId) . '/order.json';
}

function ycr_adhesion_order_charger(string $orderId)
{
    $chemin = ycr_adhesion_order_chemin($orderId);
    if (!is_file($chemin)) {
        return null;
    }
    $brut = @file_get_contents($chemin);
    $donnees = json_decode((string) $brut, true);
    return is_array($donnees) ? $donnees : null;
}

function ycr_adhesion_order_sauver(array $order)
{
    $id = (string) ($order['id'] ?? '');
    $dir = ycr_adhesion_order_dir($id);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new YcrAdhesionErreur('Impossible d\'enregistrer la commande.');
    }
    $json = json_encode($order, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || @file_put_contents($dir . '/order.json', $json, LOCK_EX) === false) {
        throw new YcrAdhesionErreur('Impossible d\'enregistrer la commande.');
    }
    @chmod($dir . '/order.json', 0600);
}

function ycr_adhesion_supprimer_dossier(string $dir)
{
    if (!is_dir($dir)) {
        return;
    }
    $elements = scandir($dir);
    if (is_array($elements)) {
        foreach ($elements as $element) {
            if ($element === '.' || $element === '..') {
                continue;
            }
            $chemin = $dir . '/' . $element;
            if (is_dir($chemin)) {
                ycr_adhesion_supprimer_dossier($chemin);
            } else {
                @unlink($chemin);
            }
        }
    }
    @rmdir($dir);
}

function ycr_adhesion_decoder_signature(string $dataUrl): string
{
    if (strpos($dataUrl, 'data:image/jpeg;base64,') !== 0) {
        throw new YcrAdhesionErreur('Signature manquante ou invalide.');
    }
    $base64 = substr($dataUrl, strlen('data:image/jpeg;base64,'));
    $binaire = base64_decode($base64, true);
    if ($binaire === false || strlen($binaire) < 100 || strlen($binaire) > 700000) {
        throw new YcrAdhesionErreur('Signature invalide.');
    }
    if (substr($binaire, 0, 3) !== "\xFF\xD8\xFF") {
        throw new YcrAdhesionErreur('Signature invalide.');
    }
    $infos = @getimagesizefromstring($binaire);
    if (!is_array($infos) || ($infos[2] ?? 0) !== IMAGETYPE_JPEG || $infos[0] < 40 || $infos[1] < 15 || $infos[0] > 2500 || $infos[1] > 1200) {
        throw new YcrAdhesionErreur('Signature invalide.');
    }
    return $binaire;
}

function ycr_adhesion_enregistrer_signature(string $orderDir, int $index, string $dataUrl): string
{
    $binaire = ycr_adhesion_decoder_signature($dataUrl);
    $dossier = $orderDir . '/signatures';
    if (!is_dir($dossier) && !@mkdir($dossier, 0700, true) && !is_dir($dossier)) {
        throw new YcrAdhesionErreur('Impossible d\'enregistrer la signature.');
    }
    $relatif = 'signatures/' . $index . '.jpg';
    if (@file_put_contents($orderDir . '/' . $relatif, $binaire, LOCK_EX) === false) {
        throw new YcrAdhesionErreur('Impossible d\'enregistrer la signature.');
    }
    @chmod($orderDir . '/' . $relatif, 0600);
    return $relatif;
}

function ycr_adhesion_enregistrer_document(array $fichier, string $orderDir, int $index): array
{
    $max = 5 * 1024 * 1024;
    if (!isset($fichier['error']) || is_array($fichier['error'])) {
        throw new YcrAdhesionErreur('Document manquant pour le participant ' . ($index + 1) . '.');
    }
    if ((int) $fichier['error'] === UPLOAD_ERR_NO_FILE) {
        throw new YcrAdhesionErreur('Certificat médical ou questionnaire santé obligatoire pour le participant ' . ($index + 1) . '.');
    }
    if ((int) $fichier['error'] !== UPLOAD_ERR_OK) {
        throw new YcrAdhesionErreur('Le document du participant ' . ($index + 1) . ' n\'a pas pu être transféré (taille maximale : 5 Mo).');
    }
    $tmp = (string) ($fichier['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new YcrAdhesionErreur('Document invalide pour le participant ' . ($index + 1) . '.');
    }
    $taille = (int) ($fichier['size'] ?? 0);
    if ($taille <= 0 || $taille > $max) {
        throw new YcrAdhesionErreur('Le document du participant ' . ($index + 1) . ' dépasse 5 Mo.');
    }
    $entete = (string) @file_get_contents($tmp, false, null, 0, 8);
    $ext = '';
    $mime = '';
    if (substr($entete, 0, 4) === '%PDF') {
        $ext = 'pdf';
        $mime = 'application/pdf';
    } elseif (substr($entete, 0, 3) === "\xFF\xD8\xFF") {
        $ext = 'jpg';
        $mime = 'image/jpeg';
    } elseif (substr($entete, 0, 8) === "\x89PNG\r\n\x1A\n") {
        $ext = 'png';
        $mime = 'image/png';
    } else {
        throw new YcrAdhesionErreur('Format du document du participant ' . ($index + 1) . ' non accepté (PDF, JPG ou PNG uniquement).');
    }
    $dossier = $orderDir . '/docs';
    if (!is_dir($dossier) && !@mkdir($dossier, 0700, true) && !is_dir($dossier)) {
        throw new YcrAdhesionErreur('Impossible d\'enregistrer le document.');
    }
    $relatif = 'docs/' . $index . '.' . $ext;
    if (!move_uploaded_file($tmp, $orderDir . '/' . $relatif)) {
        throw new YcrAdhesionErreur('Impossible d\'enregistrer le document du participant ' . ($index + 1) . '.');
    }
    @chmod($orderDir . '/' . $relatif, 0600);
    $nomOriginal = ycr_adhesion_texte(basename((string) ($fichier['name'] ?? 'document.' . $ext)), 180);
    return [
        'file' => $relatif,
        'mime' => $mime,
        'name' => $nomOriginal !== '' ? $nomOriginal : 'document.' . $ext,
        'size' => $taille,
    ];
}

function ycr_adhesion_secret(): string
{
    $config = ycr_adhesion_config();
    $secret = trim((string) ($config['adhesion_link_secret'] ?? ''));
    if ($secret !== '') {
        return $secret;
    }
    $fichier = ycr_adhesion_storage_dir() . '/secret.key';
    if (is_file($fichier)) {
        $existant = trim((string) @file_get_contents($fichier));
        if ($existant !== '') {
            return $existant;
        }
    }
    $nouveau = bin2hex(random_bytes(32));
    if (@file_put_contents($fichier, $nouveau, LOCK_EX) === false) {
        throw new YcrAdhesionErreur('Impossible de générer la clé de sécurité.');
    }
    @chmod($fichier, 0600);
    return $nouveau;
}

function ycr_adhesion_signer_document(string $orderId, int $index, int $expiration): string
{
    return hash_hmac('sha256', $orderId . '|' . $index . '|' . $expiration, ycr_adhesion_secret());
}

function ycr_adhesion_doc_url(string $orderId, int $index, $ttlJours = null): string
{
    $config = ycr_adhesion_config();
    if ($ttlJours === null) {
        $ttlJours = (int) ($config['adhesion_doc_ttl_days'] ?? 90);
    }
    if ($ttlJours < 1) {
        $ttlJours = 90;
    }
    $expiration = time() + $ttlJours * 86400;
    $token = ycr_adhesion_signer_document($orderId, $index, $expiration);
    return ycr_adhesion_site_url() . '/adhesion-doc.php?o=' . rawurlencode($orderId)
        . '&i=' . $index . '&e=' . $expiration . '&t=' . $token;
}

function ycr_adhesion_intent_chemin(string $intentId): string
{
    if (!preg_match('/^[0-9]{1,20}$/', $intentId)) {
        throw new YcrAdhesionErreur('Identifiant de paiement invalide.');
    }
    return ycr_adhesion_storage_dir() . '/intents/' . $intentId . '.json';
}

function ycr_adhesion_intent_sauver(string $intentId, string $orderId)
{
    $chemin = ycr_adhesion_intent_chemin($intentId);
    @file_put_contents($chemin, json_encode(['order_id' => $orderId], JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($chemin, 0600);
}

function ycr_adhesion_intent_order_id(string $intentId): string
{
    try {
        $chemin = ycr_adhesion_intent_chemin($intentId);
    } catch (YcrAdhesionErreur $e) {
        return '';
    }
    if (!is_file($chemin)) {
        return '';
    }
    $donnees = json_decode((string) @file_get_contents($chemin), true);
    $orderId = is_array($donnees) ? (string) ($donnees['order_id'] ?? '') : '';
    return preg_match('/^[a-f0-9]{32}$/', $orderId) ? $orderId : '';
}

function ycr_adhesion_http(string $methode, string $url, array $entetes = [], $corps = null, int $timeout = 25): array
{
    $methode = strtoupper($methode);
    if (!function_exists('curl_init')) {
        throw new YcrAdhesionErreur('L\'extension PHP cURL est requise pour le paiement HelloAsso.');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $methode,
        CURLOPT_HTTPHEADER => $entetes,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    if ($corps !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $corps);
    }
    $reponse = curl_exec($ch);
    $statut = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $erreur = curl_error($ch);
    curl_close($ch);
    if ($reponse === false) {
        throw new YcrAdhesionErreur('Service de paiement injoignable : ' . $erreur);
    }
    return ['status' => $statut, 'body' => (string) $reponse, 'json' => json_decode((string) $reponse, true)];
}

function ycr_adhesion_helloasso_identifiants(): array
{
    $config = ycr_adhesion_config();
    $clientId = trim((string) ($config['helloasso_client_id'] ?? ''));
    $clientSecret = trim((string) ($config['helloasso_client_secret'] ?? ''));
    $slug = trim((string) ($config['helloasso_org_slug'] ?? 'ycr76-yacht-club-rouen-76'));
    if ($clientId === '' || $clientSecret === '' || $slug === '') {
        throw new YcrAdhesionErreur('Le paiement HelloAsso n\'est pas encore configuré.');
    }
    return ['client_id' => $clientId, 'client_secret' => $clientSecret, 'slug' => $slug];
}

function ycr_adhesion_helloasso_base(): string
{
    $config = ycr_adhesion_config();
    return rtrim((string) ($config['helloasso_api_base'] ?? 'https://api.helloasso.com'), '/');
}

function ycr_adhesion_helloasso_token(bool $forcer = false): string
{
    $cache = ycr_adhesion_storage_dir() . '/cache/helloasso-token.json';
    if (!$forcer && is_file($cache)) {
        $donnees = json_decode((string) @file_get_contents($cache), true);
        if (is_array($donnees) && !empty($donnees['access_token']) && (int) ($donnees['expires_at'] ?? 0) > time() + 60) {
            return (string) $donnees['access_token'];
        }
    }
    $id = ycr_adhesion_helloasso_identifiants();
    $corps = http_build_query([
        'client_id' => $id['client_id'],
        'client_secret' => $id['client_secret'],
        'grant_type' => 'client_credentials',
    ]);
    $reponse = ycr_adhesion_http(
        'POST',
        ycr_adhesion_helloasso_base() . '/oauth2/token',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        $corps
    );
    $json = is_array($reponse['json']) ? $reponse['json'] : [];
    if ($reponse['status'] < 200 || $reponse['status'] >= 300 || empty($json['access_token'])) {
        ycr_adhesion_log('HelloAsso OAuth en échec', ['status' => $reponse['status']]);
        throw new YcrAdhesionErreur('Le service de paiement HelloAsso est momentanément indisponible.');
    }
    $expiresIn = (int) ($json['expires_in'] ?? 1800);
    @file_put_contents($cache, json_encode([
        'access_token' => $json['access_token'],
        'expires_at' => time() + max(120, $expiresIn),
    ]), LOCK_EX);
    @chmod($cache, 0600);
    return (string) $json['access_token'];
}

function ycr_adhesion_helloasso_requete(string $methode, string $chemin, $payload = null): array
{
    $id = ycr_adhesion_helloasso_identifiants();
    $url = ycr_adhesion_helloasso_base() . $chemin;
    $corps = $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    for ($essai = 0; $essai < 2; $essai++) {
        $token = ycr_adhesion_helloasso_token($essai === 1);
        $entetes = [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        $reponse = ycr_adhesion_http($methode, $url, $entetes, $corps, 25);
        if ($reponse['status'] === 401 && $essai === 0) {
            continue;
        }
        return $reponse;
    }
    throw new YcrAdhesionErreur('Le service de paiement HelloAsso est momentanément indisponible.');
}

function ycr_adhesion_helloasso_creer_checkout(array $order, array $pricing): array
{
    $id = ycr_adhesion_helloasso_identifiants();
    $base = ycr_adhesion_site_url();
    $participant = $order['participants'][0] ?? [];
    $total = (int) $pricing['total_cents'];
    $don = (int) ($pricing['don_cents'] ?? 0);
    $plan = ycr_adhesion_plan_commande($order);
    $initial = (int) ($plan['initial_cents'] ?? $total);
    $itemName = 'Adhésion YCRouen76 ' . (int) $order['year'] . ' - ' . (string) $order['ref'] . ($don > 0 ? ' + don' : '');
    if (function_exists('mb_substr')) {
        $itemName = mb_substr($itemName, 0, 250, 'UTF-8');
    } else {
        $itemName = substr($itemName, 0, 250);
    }
    $payload = [
        'totalAmount' => $total,
        'initialAmount' => $initial,
        'itemName' => $itemName,
        'backUrl' => $base . '/le-club/renouvellement-adhesion/',
        'errorUrl' => $base . '/adhesion-retour.php?erreur=1',
        'returnUrl' => $base . '/adhesion-retour.php',
        'containsDonation' => $don > 0,
        'payer' => [
            'firstName' => (string) $order['payer']['first_name'],
            'lastName' => (string) $order['payer']['last_name'],
            'email' => (string) $order['payer']['email'],
            'address' => (string) ($participant['adresse'] ?? ''),
            'city' => (string) ($participant['ville'] ?? ''),
            'zipCode' => (string) ($participant['code_postal'] ?? ''),
            'country' => 'FRA',
        ],
        'metadata' => [
            'orderId' => (string) $order['id'],
            'ref' => (string) $order['ref'],
            'totalCents' => $total,
            'paymentMode' => (string) ($plan['mode'] ?? 'full'),
            'donationCents' => $don,
        ],
    ];
    $terms = [];
    foreach (($plan['terms'] ?? []) as $term) {
        if (!empty($term['date']) && !empty($term['amount_cents'])) {
            $terms[] = [
                'amount' => (int) $term['amount_cents'],
                'date' => (string) $term['date'],
            ];
        }
    }
    if ($terms) {
        $payload['terms'] = $terms;
    }
    $chemin = '/v5/organizations/' . rawurlencode($id['slug']) . '/checkout-intents';
    $reponse = ycr_adhesion_helloasso_requete('POST', $chemin, $payload);
    $json = is_array($reponse['json']) ? $reponse['json'] : [];
    if ($reponse['status'] < 200 || $reponse['status'] >= 300 || empty($json['redirectUrl']) || empty($json['id'])) {
        ycr_adhesion_log('HelloAsso checkout en échec', [
            'status' => $reponse['status'],
            'reponse' => $reponse['body'] !== '' ? substr($reponse['body'], 0, 800) : '',
        ]);
        throw new YcrAdhesionErreur('Le paiement en ligne est momentanément indisponible. Merci de réessayer ou de contacter le secrétariat.');
    }
    return [
        'intent_id' => (string) $json['id'],
        'redirect_url' => (string) $json['redirectUrl'],
    ];
}

function ycr_adhesion_helloasso_intent(string $intentId): array
{
    $id = ycr_adhesion_helloasso_identifiants();
    $chemin = '/v5/organizations/' . rawurlencode($id['slug']) . '/checkout-intents/' . rawurlencode($intentId);
    $reponse = ycr_adhesion_helloasso_requete('GET', $chemin);
    if ($reponse['status'] === 404) {
        return [];
    }
    if ($reponse['status'] < 200 || $reponse['status'] >= 300 || !is_array($reponse['json'])) {
        ycr_adhesion_log('Lecture intention HelloAsso en échec', ['status' => $reponse['status'], 'intent' => $intentId]);
        throw new YcrAdhesionErreur('Impossible de vérifier le paiement auprès de HelloAsso.');
    }
    return $reponse['json'];
}

function ycr_adhesion_helloasso_analyser_paiement(array $intent, int $totalAttendu): array
{
    $order = isset($intent['order']) && is_array($intent['order']) ? $intent['order'] : null;
    if ($order === null) {
        return ['paye' => false, 'order_id' => null, 'payment_id' => null];
    }
    $orderId = $order['id'] ?? null;
    $paye = false;
    $paymentId = null;

    $montantPaye = 0;
    if (isset($order['payments']) && is_array($order['payments'])) {
        foreach ($order['payments'] as $paiement) {
            $etat = strtolower((string) ($paiement['state'] ?? ''));
            if (in_array($etat, ['authorized', 'registered', 'processed'], true)) {
                $montantPaye += (int) ($paiement['amount'] ?? 0);
                if ($paymentId === null && isset($paiement['id'])) {
                    $paymentId = $paiement['id'];
                }
            }
        }
    }
    if ($montantPaye >= $totalAttendu) {
        $paye = true;
    }
    if (!$paye && isset($order['items']) && is_array($order['items'])) {
        $totalItems = 0;
        $tousTraites = count($order['items']) > 0;
        foreach ($order['items'] as $item) {
            if (strtolower((string) ($item['state'] ?? '')) !== 'processed') {
                $tousTraites = false;
                break;
            }
            $totalItems += (int) ($item['amount'] ?? 0);
        }
        if ($tousTraites && $totalItems >= $totalAttendu) {
            $paye = true;
        }
    }
    if (!$paye && isset($intent['state']) && strtolower((string) $intent['state']) === 'processed') {
        $montantOrder = 0;
        if (isset($order['amount']['total'])) {
            $montantOrder = (int) $order['amount']['total'];
        } elseif (isset($order['amount']) && is_numeric($order['amount'])) {
            $montantOrder = (int) $order['amount'];
        }
        if ($montantOrder >= $totalAttendu) {
            $paye = true;
        }
    }
    return ['paye' => $paye, 'order_id' => $orderId, 'payment_id' => $paymentId];
}

function ycr_adhesion_pdf_texte($texte): string
{
    $texte = str_replace(['€', 'œ', 'Œ'], [' EUR', 'oe', 'OE'], (string) $texte);
    if (function_exists('iconv')) {
        $converti = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $texte);
        if ($converti !== false) {
            return $converti;
        }
    }
    if (function_exists('mb_convert_encoding')) {
        return mb_convert_encoding($texte, 'ISO-8859-1', 'UTF-8');
    }
    return $texte;
}

function ycr_adhesion_generer_pdf(array $order, string $cheminPdf)
{
    $orderDir = ycr_adhesion_order_dir((string) $order['id']);
    $participants = $order['participants'];
    $pricing = $order['pricing'];
    $annee = (int) $order['year'];
    $nb = count($participants);
    $planPaiement = ycr_adhesion_plan_commande($order);

    $pdf = new FPDF('P', 'mm', 'A4');
    $pdf->SetMargins(15, 18, 15);
    $pdf->SetAutoPageBreak(true, 14);
    $pdf->SetTitle(ycr_adhesion_pdf_texte('Adhésion YCRouen76 ' . $annee . ' - ' . $order['ref']));
    $pdf->SetAuthor('YCRouen76');

    foreach ($participants as $i => $p) {
        $pdf->AddPage();
        $pdf->SetFillColor(11, 58, 93);
        $pdf->Rect(0, 0, 210, 18, 'F');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->SetXY(15, 4);
        $pdf->Cell(112, 9, ycr_adhesion_pdf_texte('YCRouen76 - Adhésion ' . $annee), 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->SetXY(125, 4);
        $pdf->Cell(70, 9, ycr_adhesion_pdf_texte('Réf. ' . $order['ref']), 0, 0, 'R');

        $pdf->SetTextColor(34, 49, 58);
        $pdf->SetY(24);
        $pdf->SetFont('Helvetica', 'B', 15);
        $pdf->Cell(0, 8, ycr_adhesion_pdf_texte('Fiche participant ' . ($i + 1) . ' / ' . $nb), 0, 1);
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->Cell(0, 7, ycr_adhesion_pdf_texte($p['first_name'] . ' ' . strtoupper($p['last_name'])), 0, 1);
        $pdf->Ln(1);

        $ligne = function (string $label, string $valeur) use ($pdf) {
            $pdf->SetFont('Helvetica', 'B', 9);
            $pdf->Cell(52, 5, ycr_adhesion_pdf_texte($label), 0, 0);
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->Cell(0, 5, ycr_adhesion_pdf_texte($valeur), 0, 1);
        };

        $statutAge = !empty($p['mineur'])
            ? 'Mineur au 1er janvier ' . $annee . ' (tarif jeune)'
            : 'Majeur au 1er janvier ' . $annee;
        $ligne('Nom et prénom', $p['first_name'] . ' ' . $p['last_name']);
        $ligne('Date de naissance', ycr_adhesion_date_fr($p['birthdate']) . ' - ' . $statutAge);
        $ligne('Statut licence', ycr_adhesion_libelle_licencie((string) $p['licencie']));
        $numeroLicence = trim((string) ($p['numero_licence'] ?? ''));
        $ligne('N° de licence', $numeroLicence !== '' ? $numeroLicence : 'Non renseigné');
        $ligne('Souhaite naviguer', !empty($p['navigue']) ? 'Oui' : 'Non');
        $ligne('Adresse', $p['adresse']);
        $ligne('Code postal / ville', $p['code_postal'] . ' ' . $p['ville']);
        $telephone = trim((string) ($p['telephone'] ?? ''));
        $ligne('Téléphone', $telephone !== '' ? $telephone : 'Non renseigné');
        $email = trim((string) ($p['email'] ?? ''));
        $ligne('E-mail', $email !== '' ? $email : 'Non renseigné');
        if (!empty($p['mineur'])) {
            $ligne('Responsable légal', trim((string) $p['responsable_prenom'] . ' ' . (string) $p['responsable_nom']));
        }
        $urgenceNomComplet = trim((string) ($p['urgence_prenom'] ?? '') . ' ' . (string) ($p['urgence_nom'] ?? ''));
        $urgenceTel = trim((string) ($p['urgence_tel'] ?? ''));
        $urgenceValeur = trim($urgenceNomComplet . ($urgenceTel !== '' ? ' - ' . $urgenceTel : ''));
        $ligne('Contact d\'urgence', $urgenceValeur !== '' ? $urgenceValeur : 'Non renseigné');

        if (!empty($p['navigue'])) {
            $options = [];
            if (!empty($p['ecole_voile'])) {
                $options[] = 'École de voile';
            }
            $semestres = [];
            if (!empty($p['senior_semestre_1'])) {
                $semestres[] = '1er semestre';
            }
            if (!empty($p['senior_semestre_2'])) {
                $semestres[] = '2nd semestre';
            }
            if ($semestres) {
                $options[] = 'Voile sénior (' . implode(', ', $semestres) . ')';
            }
            $ligne('Options', $options ? implode(' ; ', $options) : 'Aucune');
        }

        $ligne('Droit à l\'image', !empty($p['droit_image']) ? 'Oui - autorisation accordée' : 'Non - refus');
        if (!empty($p['droit_image'])) {
            $pdf->SetFont('Helvetica', 'I', 7.5);
            $pdf->MultiCell(0, 4, ycr_adhesion_pdf_texte('J\'autorise la prise et la diffusion de photographies sur le site internet et les réseaux sociaux de l\'association dans le cadre de son activité.'), 0, 1);
            $pdf->SetFont('Helvetica', '', 9);
        }

        $nomDoc = (string) ($p['document']['name'] ?? 'Document fourni');
        $ligne('Certificat / questionnaire', $nomDoc . ' (lien privé dans l\'e-mail)');

        $pdf->Ln(2);
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Cell(0, 5, ycr_adhesion_pdf_texte('Détail tarifaire'), 0, 1);
        $pdf->SetFont('Helvetica', '', 9);
        $totalParticipant = 0;
        foreach ($pricing['lignes'] as $lignePrix) {
            if ($lignePrix['participant'] === $i) {
                $pdf->Cell(150, 5, ycr_adhesion_pdf_texte('- ' . $lignePrix['libelle']), 0, 0);
                $pdf->Cell(30, 5, ycr_adhesion_pdf_texte(ycr_adhesion_eur((int) $lignePrix['montant_cents'])), 0, 1, 'R');
                $totalParticipant += (int) $lignePrix['montant_cents'];
            }
        }
        if ($i === 0) {
            foreach ($pricing['lignes'] as $lignePrix) {
                if ($lignePrix['participant'] === null) {
                    $pdf->Cell(150, 5, ycr_adhesion_pdf_texte('- ' . $lignePrix['libelle']), 0, 0);
                    $pdf->Cell(30, 5, ycr_adhesion_pdf_texte(ycr_adhesion_eur((int) $lignePrix['montant_cents'])), 0, 1, 'R');
                }
            }
        }
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->Cell(150, 5, ycr_adhesion_pdf_texte('Part participant'), 0, 0);
        $pdf->Cell(30, 5, ycr_adhesion_pdf_texte(ycr_adhesion_eur($totalParticipant)), 0, 1, 'R');
        $pdf->Cell(150, 5, ycr_adhesion_pdf_texte('Total de la commande'), 0, 0);
        $pdf->Cell(30, 5, ycr_adhesion_pdf_texte(ycr_adhesion_eur((int) $pricing['total_cents'])), 0, 1, 'R');
        if ($i === 0 && ($planPaiement['mode'] ?? 'full') === '3x') {
            $echeances = [];
            $echeances[] = '1er règlement de ' . ycr_adhesion_eur((int) ($planPaiement['initial_cents'] ?? 0))
                . ' le ' . ycr_adhesion_date_fr((string) ($planPaiement['initial_date'] ?? ''));
            foreach (($planPaiement['terms'] ?? []) as $terme) {
                $echeances[] = ycr_adhesion_eur((int) ($terme['amount_cents'] ?? 0))
                    . ' le ' . ycr_adhesion_date_fr((string) ($terme['date'] ?? ''));
            }
            $pdf->SetFont('Helvetica', '', 8);
            $pdf->MultiCell(0, 4, ycr_adhesion_pdf_texte('Règlement en 3 fois : ' . implode(', puis ', $echeances) . ' (prélèvements automatiques HelloAsso).'), 0, 'L');
        }

        $pdf->Ln(4);
        $ySignature = max($pdf->GetY(), 225);
        $pdf->SetFont('Helvetica', 'B', 9);
        $labelSignature = !empty($p['mineur']) ? 'Signature du responsable légal' : 'Signature du participant';
        $pdf->SetXY(15, $ySignature);
        $pdf->Cell(80, 5, ycr_adhesion_pdf_texte($labelSignature), 0, 1);
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->Cell(80, 4, ycr_adhesion_pdf_texte('Fait le ' . date('d/m/Y') . ' - ' . $p['first_name'] . ' ' . strtoupper($p['last_name'])), 0, 1);
        $cheminSignature = $orderDir . '/' . (string) ($p['signature_file'] ?? '');
        $yImage = $pdf->GetY() + 1;
        if (!empty($p['signature_file']) && is_file($cheminSignature)) {
            $pdf->Image($cheminSignature, 15, $yImage, 70, 22, 'JPEG');
        }
        $pdf->SetDrawColor(200, 210, 216);
        $pdf->Rect(15, $yImage, 70, 22);
        $pdf->SetXY(95, $yImage + 4);
        $pdf->SetFont('Helvetica', 'I', 8);
        $pdf->MultiCell(95, 4, ycr_adhesion_pdf_texte('Document généré automatiquement après validation du paiement HelloAsso. Référence de commande : ' . $order['ref']), 0, 'L');

        $pdf->SetAutoPageBreak(false);
        $pdf->SetXY(15, 284);
        $pdf->SetFont('Helvetica', 'I', 7.5);
        $pdf->SetTextColor(110, 120, 128);
        $pdf->Cell(0, 5, ycr_adhesion_pdf_texte('YCRouen76 - Adhésion ' . $annee . ' - ' . $order['ref'] . ' - page ' . $pdf->PageNo() . ' / ' . $nb), 0, 0, 'C');
        $pdf->SetAutoPageBreak(true, 14);
    }

    $dossierPdf = dirname($cheminPdf);
    if (!is_dir($dossierPdf) && !@mkdir($dossierPdf, 0700, true) && !is_dir($dossierPdf)) {
        throw new YcrAdhesionErreur('Impossible de générer le PDF.');
    }
    $pdf->Output('F', $cheminPdf);
    @chmod($cheminPdf, 0600);
}

function ycr_adhesion_chemin_pdf(array $order): string
{
    $nom = 'attestation-' . $order['ref'] . '.pdf';
    $nom = preg_replace('/[^A-Za-z0-9._-]/', '-', $nom);
    return ycr_adhesion_order_dir((string) $order['id']) . '/' . $nom;
}

function ycr_adhesion_envoyer_email(array $order, string $cheminPdf): bool
{
    $config = ycr_adhesion_config();
    $destinataire = ycr_adhesion_contact_email();
    $from = trim((string) ($config['contact_email'] ?? 'contact@ycr76.fr'));
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $from = 'contact@ycr76.fr';
    }
    $payer = $order['payer'];
    $annee = (int) $order['year'];
    $ref = (string) $order['ref'];
    $total = ycr_adhesion_eur((int) $order['pricing']['total_cents']);
    $don = (int) ($order['pricing']['don_cents'] ?? 0);
    $ttl = (int) ($config['adhesion_doc_ttl_days'] ?? 90);
    $planPaiement = ycr_adhesion_plan_commande($order);
    $modePaiement = (string) ($planPaiement['mode'] ?? 'full');
    if ($modePaiement === '3x') {
        $detailsPaiement = "Paiement en 3 fois (premier règlement encaissé, prochaines échéances programmées) :\n"
            . '- 1er règlement le ' . ycr_adhesion_date_fr((string) ($planPaiement['initial_date'] ?? '')) . ' : ' . ycr_adhesion_eur((int) ($planPaiement['initial_cents'] ?? 0)) . "\n";
        foreach (($planPaiement['terms'] ?? []) as $echeance) {
            $detailsPaiement .= '- prélèvement prévu le ' . ycr_adhesion_date_fr((string) ($echeance['date'] ?? ''))
                . ' : ' . ycr_adhesion_eur((int) ($echeance['amount_cents'] ?? 0)) . "\n";
        }
    } else {
        $detailsPaiement = "Paiement comptant : " . $total . "\n";
    }

    $lignesTexte = [];
    foreach ($order['participants'] as $i => $p) {
        $emailParticipant = trim((string) ($p['email'] ?? ''));
        $telParticipant = trim((string) ($p['telephone'] ?? ''));
        $numLicence = trim((string) ($p['numero_licence'] ?? ''));
        $lignesTexte[] = 'Participant ' . ($i + 1) . ' : ' . $p['first_name'] . ' ' . $p['last_name']
            . ' - né(e) le ' . ycr_adhesion_date_fr($p['birthdate'])
            . ' - ' . (!empty($p['mineur']) ? 'mineur' : 'majeur')
            . ' - statut licence : ' . ycr_adhesion_libelle_licencie((string) $p['licencie'])
            . ($numLicence !== '' ? ' (n° ' . $numLicence . ')' : '')
            . ' - navigue : ' . (!empty($p['navigue']) ? 'oui' : 'non')
            . ' - e-mail : ' . ($emailParticipant !== '' ? $emailParticipant : 'non renseigné')
            . ' - téléphone : ' . ($telParticipant !== '' ? $telParticipant : 'non renseigné');
    }
    $liensDocs = '';
    foreach ($order['participants'] as $i => $p) {
        if (!empty($p['document']['file'])) {
            $url = ycr_adhesion_doc_url((string) $order['id'], $i, $ttl);
            $liensDocs .= '- ' . $p['first_name'] . ' ' . $p['last_name'] . ' ('
                . ($p['document']['name'] ?? 'document') . ') : ' . $url . "\n";
        }
    }

    $introduction = $modePaiement === '3x'
        ? 'Une adhésion en ligne a été validée sur HelloAsso avec un paiement en 3 fois.'
        : 'Une adhésion en ligne a été réglée sur HelloAsso.';
    $texte = "Bonjour,\n\n"
        . $introduction . "\n\n"
        . "Référence : " . $ref . "\n"
        . "Année : " . $annee . "\n"
        . "Montant total : " . $total . "\n"
        . ($don > 0 ? "Dont don supplémentaire au club : " . ycr_adhesion_eur($don) . "\n" : '')
        . $detailsPaiement
        . "Payeur : " . $payer['first_name'] . ' ' . $payer['last_name'] . ' <' . $payer['email'] . ">\n"
        . "Commande HelloAsso : " . (string) ($order['helloasso']['order_id'] ?? '-') . "\n"
        . "Paiement HelloAsso : " . (string) ($order['helloasso']['payment_id'] ?? '-') . "\n\n"
        . "Participants :\n" . implode("\n", $lignesTexte) . "\n\n"
        . "Le PDF récapitulatif (une page par participant, avec les signatures) est joint à cet e-mail.\n\n"
        . "Certificats médicaux / questionnaires santé (liens privés valables " . $ttl . " jours) :\n"
        . ($liensDocs !== '' ? $liensDocs : "Aucun document fourni.\n")
        . "\nCordialement,\nLe site du YCRouen76\n";

    $boundary = '=_ycr_adhesion_' . bin2hex(random_bytes(8));
    $sujet = '=?UTF-8?B?' . base64_encode('Adhésion YCRouen76 ' . $annee . ' réglée - ' . $ref) . '?=';
    $entetes = [
        'MIME-Version: 1.0',
        'From: YCRouen76 <' . $from . '>',
        'Reply-To: ' . $payer['email'],
        'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
        'X-Mailer: PHP/' . PHP_VERSION,
    ];

    $corps = '--' . $boundary . "\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($texte), 76, "\r\n") . "\r\n";

    if (is_file($cheminPdf)) {
        $nomPdf = 'adhesion-' . preg_replace('/[^A-Za-z0-9._-]/', '-', $ref) . '.pdf';
        $contenuPdf = (string) file_get_contents($cheminPdf);
        $corps .= '--' . $boundary . "\r\n"
            . 'Content-Type: application/pdf; name="' . $nomPdf . "\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . 'Content-Disposition: attachment; filename="' . $nomPdf . "\"\r\n\r\n"
            . chunk_split(base64_encode($contenuPdf), 76, "\r\n") . "\r\n";
    }
    $corps .= '--' . $boundary . "--\r\n";

    if (!function_exists('mail')) {
        return false;
    }
    $envoye = @mail($destinataire, $sujet, $corps, implode("\r\n", $entetes));
    if (!$envoye) {
        ycr_adhesion_log('Envoi e-mail adhésion en échec', ['ref' => $ref]);
    }
    return (bool) $envoye;
}

/**
 * Vérifie le paiement HelloAsso puis génère le PDF et envoie l'e-mail (idempotent).
 */
function ycr_adhesion_finaliser(string $orderId, $intent = null): array
{
    $order = ycr_adhesion_order_charger($orderId);
    if ($order === null) {
        throw new YcrAdhesionErreur('Commande introuvable.');
    }
    $total = (int) $order['pricing']['total_cents'];
    $planPaiement = ycr_adhesion_plan_commande($order);
    $attendu = (($planPaiement['mode'] ?? 'full') === '3x')
        ? (int) ($planPaiement['initial_cents'] ?? $total)
        : $total;
    if ($intent === null) {
        $intentId = (string) ($order['helloasso']['checkout_intent_id'] ?? '');
        if ($intentId === '') {
            throw new YcrAdhesionErreur('Paiement introuvable pour cette commande.');
        }
        $intent = ycr_adhesion_helloasso_intent($intentId);
    }
    $analyse = ycr_adhesion_helloasso_analyser_paiement($intent, $attendu);
    if (empty($analyse['paye'])) {
        return ['paye' => false, 'order' => $order];
    }

    $orderDir = ycr_adhesion_order_dir($orderId);
    $verrou = fopen($orderDir . '/finalize.lock', 'c');
    if ($verrou === false) {
        throw new YcrAdhesionErreur('Impossible de verrouiller la commande.');
    }
    flock($verrou, LOCK_EX);
    try {
        $order = ycr_adhesion_order_charger($orderId);
        if ($order === null) {
            throw new YcrAdhesionErreur('Commande introuvable.');
        }
        $dejaPaye = ($order['status'] ?? '') === 'paid';
        if (!$dejaPaye) {
            $order['status'] = 'paid';
            $order['paid_at'] = date('c');
        }
        if (!isset($order['helloasso']) || !is_array($order['helloasso'])) {
            $order['helloasso'] = [];
        }
        if (!empty($analyse['order_id'])) {
            $order['helloasso']['order_id'] = $analyse['order_id'];
        }
        if (!empty($analyse['payment_id'])) {
            $order['helloasso']['payment_id'] = $analyse['payment_id'];
        }
        ycr_adhesion_order_sauver($order);

        $cheminPdf = ycr_adhesion_chemin_pdf($order);
        if (!is_file($cheminPdf)) {
            ycr_adhesion_generer_pdf($order, $cheminPdf);
            $order['pdf_file'] = basename($cheminPdf);
            ycr_adhesion_order_sauver($order);
        }

        if (empty($order['email_sent_at'])) {
            if (ycr_adhesion_envoyer_email($order, $cheminPdf)) {
                $order['email_sent_at'] = date('c');
                unset($order['email_error']);
            } else {
                $order['email_error'] = 'Envoi e-mail en échec le ' . date('c');
                ycr_adhesion_log('E-mail adhésion non envoyé', ['ref' => $order['ref']]);
            }
            ycr_adhesion_order_sauver($order);
        }
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }

    return ['paye' => true, 'email_sent' => !empty($order['email_sent_at']), 'order' => $order];
}

function ycr_adhesion_recaptcha_valide(string $secret): bool
{
    $reponse = trim((string) ($_POST['g-recaptcha-response'] ?? ''));
    if ($secret === '' || $reponse === '') {
        return false;
    }
    $donnees = http_build_query([
        'secret' => $secret,
        'response' => $reponse,
        'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
    ]);
    if (function_exists('curl_init')) {
        $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $donnees,
            CURLOPT_TIMEOUT => 10,
        ]);
        $reponseApi = curl_exec($ch);
        curl_close($ch);
    } else {
        $contexte = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $donnees,
                'timeout' => 10,
            ],
        ]);
        $reponseApi = @file_get_contents('https://www.google.com/recaptcha/api/siteverify', false, $contexte);
    }
    $resultat = json_decode((string) $reponseApi, true);
    return is_array($resultat) && !empty($resultat['success']);
}
