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

function ycr_adhesion_date_reference(?DateTimeImmutable $date = null): DateTimeImmutable
{
    $fuseau = new DateTimeZone('Europe/Paris');
    if ($date !== null) {
        return $date->setTimezone($fuseau);
    }
    $config = ycr_adhesion_config();
    $reference = trim((string) ($config['adhesion_date_reference'] ?? ''));
    if ($reference !== '') {
        try {
            return (new DateTimeImmutable($reference, $fuseau))->setTimezone($fuseau);
        } catch (Throwable $e) {
            // Une date de référence invalide est ignorée.
        }
    }
    return new DateTimeImmutable('now', $fuseau);
}

function ycr_adhesion_annee(?DateTimeImmutable $date = null): int
{
    $config = ycr_adhesion_config();
    $annee = (int) ($config['adhesion_annee'] ?? 0);
    return $annee > 2000 ? $annee : (int) ycr_adhesion_date_reference($date)->format('Y');
}

function ycr_adhesion_annees_disponibles(?DateTimeImmutable $date = null): array
{
    $reference = ycr_adhesion_date_reference($date);
    $anneeBase = ycr_adhesion_annee($reference);
    $annees = [$anneeBase];
    if ($reference->format('Y-m-d') >= sprintf('%04d-11-01', $anneeBase)) {
        $annees[] = $anneeBase + 1;
    }
    return $annees;
}

function ycr_adhesion_annee_choisie($valeur, ?DateTimeImmutable $date = null, ?array &$erreurs = null): int
{
    $disponibles = ycr_adhesion_annees_disponibles($date);
    $parDefaut = $disponibles[count($disponibles) - 1];
    if ($valeur === null || $valeur === '') {
        return $parDefaut;
    }
    $annee = is_int($valeur) ? $valeur : (is_string($valeur) && ctype_digit(trim($valeur)) ? (int) trim($valeur) : 0);
    if (!in_array($annee, $disponibles, true)) {
        if ($erreurs !== null) {
            $erreurs[] = 'Année de renouvellement invalide.';
        }
        return $parDefaut;
    }
    return $annee;
}

function ycr_adhesion_taux_reduction(int $annee, ?DateTimeImmutable $date = null): int
{
    $reference = ycr_adhesion_date_reference($date)->format('Y-m-d');
    if ($reference >= sprintf('%04d-11-01', $annee)) {
        return 80;
    }
    if ($reference >= sprintf('%04d-09-01', $annee)) {
        return 50;
    }
    return 0;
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

function ycr_adhesion_texte_ligne($valeur, int $max = 255): string
{
    $texte = ycr_adhesion_texte($valeur, $max);
    return trim((string) preg_replace('/\s+/', ' ', $texte));
}

function ycr_adhesion_pays_liste(): array
{
    static $liste = null;
    if ($liste !== null) {
        return $liste;
    }
    $liste = [];
    $fichier = __DIR__ . '/adhesion-pays.json';
    $contenu = @file_get_contents($fichier);
    $brut = $contenu !== false ? json_decode($contenu, true) : null;
    if (is_array($brut)) {
        foreach ($brut as $pays) {
            if (!is_array($pays)) {
                continue;
            }
            $code = strtoupper(trim((string) ($pays['code'] ?? '')));
            $code3 = strtoupper(trim((string) ($pays['code3'] ?? '')));
            $nom = trim((string) ($pays['nom'] ?? ''));
            if (preg_match('/^[A-Z]{2}$/', $code) && preg_match('/^[A-Z]{3}$/', $code3) && $nom !== '') {
                $liste[$code] = ['code' => $code, 'code3' => $code3, 'nom' => $nom];
            }
        }
    }
    if (!$liste) {
        $liste = ['FR' => ['code' => 'FR', 'code3' => 'FRA', 'nom' => 'France']];
    }
    return $liste;
}

function ycr_adhesion_pays_code3(string $pays): string
{
    $pays = strtoupper(trim($pays));
    $liste = ycr_adhesion_pays_liste();
    return $liste[$pays]['code3'] ?? 'FRA';
}

function ycr_adhesion_pays_libelle(string $pays): string
{
    $pays = strtoupper(trim($pays));
    if ($pays === '') {
        $pays = 'FR';
    }
    $liste = ycr_adhesion_pays_liste();
    return $liste[$pays]['nom'] ?? ($liste['FR']['nom'] ?? 'France');
}

function ycr_adhesion_adresse_normaliser(array $brut, string $prefixe): array
{
    $complement1 = ycr_adhesion_texte_ligne($brut[$prefixe . 'adresse_complement_1'] ?? '', 100);
    $complement2 = ycr_adhesion_texte_ligne($brut[$prefixe . 'adresse_complement_2'] ?? '', 100);
    $voie = ycr_adhesion_texte_ligne($brut[$prefixe . 'adresse_voie'] ?? '', 200);
    $bpLieuDit = ycr_adhesion_texte_ligne($brut[$prefixe . 'adresse_bp_lieu_dit'] ?? '', 100);
    $legacy = ycr_adhesion_texte($brut[$prefixe . 'adresse'] ?? '', 500);
    $structure = $complement1 !== '' || $complement2 !== '' || $voie !== '' || $bpLieuDit !== '';
    $lignes = array_values(array_filter([$complement1, $complement2, $voie, $bpLieuDit], static function ($ligne) {
        return $ligne !== '';
    }));
    $adresse = $structure ? implode("\n", $lignes) : $legacy;
    $designation = $structure ? ($voie !== '') : ($legacy !== '');
    $pays = strtoupper(trim((string) ($brut[$prefixe . 'pays'] ?? '')));
    if ($pays === '') {
        $pays = 'FR';
    }
    return [
        'complement_1' => $complement1,
        'complement_2' => $complement2,
        'voie' => $voie,
        'bp_lieu_dit' => $bpLieuDit,
        'adresse' => $adresse,
        'designation_renseignee' => $designation,
        'code_postal' => ycr_adhesion_texte($brut[$prefixe . 'code_postal'] ?? '', 12),
        'ville' => ycr_adhesion_texte($brut[$prefixe . 'ville'] ?? '', 100),
        'pays' => $pays,
    ];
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

function ycr_adhesion_sexes(): array
{
    return [
        'Féminin',
        'Masculin',
    ];
}

function ycr_adhesion_activites_principales(): array
{
    return [
        'Habitable',
        'Dériveur',
        'Planche',
        'Kiteboard',
        'Wing',
        'Multicoque',
        'Quillard de sport',
        'Voile Radio-Commandée',
        'Vitesse',
        'Voile Tradition',
    ];
}

function ycr_adhesion_types_pratique(): array
{
    return [
        'Loisir',
        'Compétition',
        'Enseignement',
        'Organisation',
    ];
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

function ycr_adhesion_telephones_lignes(array $participant, string $prefixe): array
{
    $telephones = [];
    foreach ([
        'telephone_mobile' => 'Tel mobile',
        'telephone_fixe' => 'Tel fixe',
        'telephone_pro' => 'Tel Pro',
    ] as $suffixe => $libelle) {
        $valeur = trim((string) ($participant[$prefixe . $suffixe] ?? ''));
        if ($valeur !== '') {
            $telephones[$libelle] = $valeur;
        }
    }
    return $telephones;
}

function ycr_adhesion_telephones_participant(array $participant): array
{
    return ycr_adhesion_telephones_lignes($participant, '');
}

function ycr_adhesion_telephones_responsable(array $participant): array
{
    return ycr_adhesion_telephones_lignes($participant, 'responsable_');
}

function ycr_adhesion_normaliser_participant(array $brut, int $index, int $annee, array &$erreurs, ?DateTimeImmutable $date = null): array
{
    $nom = ycr_adhesion_texte($brut['last_name'] ?? '', 100);
    $prenom = ycr_adhesion_texte($brut['first_name'] ?? '', 100);
    $sexe = ycr_adhesion_texte($brut['sexe'] ?? '', 20);
    $nomNaissance = ycr_adhesion_texte($brut['nom_naissance'] ?? '', 100);
    $communeNaissance = ycr_adhesion_texte_ligne($brut['commune_naissance'] ?? '', 100);
    $naissance = ycr_adhesion_date_naissance_iso(ycr_adhesion_texte($brut['birthdate'] ?? '', 10));
    $licencie = strtolower(ycr_adhesion_texte($brut['licencie'] ?? '', 10));
    $nonLicencie = $licencie === 'non';
    $activitePrincipale = $nonLicencie ? ycr_adhesion_texte_ligne($brut['activite_principale'] ?? '', 50) : '';
    if ($activitePrincipale === '') {
        $activitePrincipale = 'Dériveur';
    }
    $typePratique = $nonLicencie ? ycr_adhesion_texte_ligne($brut['type_pratique'] ?? '', 50) : '';
    if ($typePratique === '') {
        $typePratique = 'Loisir';
    }
    $pratiqueCorporative = $nonLicencie && ycr_adhesion_bool($brut['pratique_corporative'] ?? false) ? 'oui' : 'non';
    $situationHandicap = $nonLicencie && ycr_adhesion_bool($brut['situation_handicap'] ?? false) ? 'oui' : 'non';
    $utilisationAdresse = $nonLicencie && ycr_adhesion_bool($brut['utilisation_adresse'] ?? false) ? 'oui' : 'non';
    $numeroLicence = ycr_adhesion_texte($brut['numero_licence'] ?? '', 30);
    $navigue = ycr_adhesion_bool($brut['navigue'] ?? false);
    $ecole = $navigue && ycr_adhesion_bool($brut['ecole_voile'] ?? false);
    $senior1 = $navigue && ycr_adhesion_bool($brut['senior_semestre_1'] ?? false);
    $senior2 = $navigue && ycr_adhesion_bool($brut['senior_semestre_2'] ?? false);
    $adresseNorm = ycr_adhesion_adresse_normaliser($brut, '');
    $adresse = $adresseNorm['adresse'];
    $cp = $adresseNorm['code_postal'];
    $ville = $adresseNorm['ville'];
    $pays = $adresseNorm['pays'];
    $telephoneMobile = ycr_adhesion_texte($brut['telephone_mobile'] ?? '', 30);
    $telephoneFixe = ycr_adhesion_texte($brut['telephone_fixe'] ?? '', 30);
    $telephonePro = ycr_adhesion_texte($brut['telephone_pro'] ?? '', 30);
    $email = ycr_adhesion_texte($brut['email'] ?? '', 190);
    $urgenceNom = ycr_adhesion_texte($brut['urgence_nom'] ?? '', 100);
    $urgencePrenom = ycr_adhesion_texte($brut['urgence_prenom'] ?? '', 100);
    $urgenceTel = ycr_adhesion_texte($brut['urgence_tel'] ?? '', 30);
    $lienBrut = $brut['urgence_lien_familial'] ?? '';
    if (is_bool($lienBrut)) {
        $urgenceLienFamilial = $lienBrut ? 'Oui' : '';
    } else {
        $urgenceLienFamilial = ycr_adhesion_texte($lienBrut, 100);
    }
    $respNom = ycr_adhesion_texte($brut['responsable_nom'] ?? '', 100);
    $respPrenom = ycr_adhesion_texte($brut['responsable_prenom'] ?? '', 100);
    $respAdresseNorm = ycr_adhesion_adresse_normaliser($brut, 'responsable_');
    $respAdresse = $respAdresseNorm['adresse'];
    $respCodePostal = $respAdresseNorm['code_postal'];
    $respVille = $respAdresseNorm['ville'];
    $respPays = $respAdresseNorm['pays'];
    $respEmail = ycr_adhesion_texte($brut['responsable_email'] ?? '', 190);
    $respTelephoneMobile = ycr_adhesion_texte($brut['responsable_telephone_mobile'] ?? '', 30);
    $respTelephoneFixe = ycr_adhesion_texte($brut['responsable_telephone_fixe'] ?? '', 30);
    $respTelephonePro = ycr_adhesion_texte($brut['responsable_telephone_pro'] ?? '', 30);
    $droitImage = $navigue && ycr_adhesion_bool($brut['droit_image'] ?? false);
    $assuranceNotice = ycr_adhesion_bool($brut['assurance_notice'] ?? false);
    $accepteReglement = $navigue && ycr_adhesion_bool($brut['accepte_reglement'] ?? false);
    $mineurAutoriseSoinsUrgence = ycr_adhesion_bool($brut['mineur_autorise_soins_urgence'] ?? false);
    $mineurAutoriseSortieSeul = $navigue && ycr_adhesion_bool($brut['mineur_autorise_sortie_seul'] ?? false);

    $prefixe = 'Participant ' . ($index + 1) . ' : ';
    $anneesDisponibles = ycr_adhesion_annees_disponibles($date);
    $anneeDemandee = $brut['annee'] ?? null;
    if ($anneeDemandee === null || $anneeDemandee === '') {
        $annee = ycr_adhesion_annee_choisie(null, $date);
    } else {
        $anneeNormalisee = is_int($anneeDemandee)
            ? $anneeDemandee
            : (is_string($anneeDemandee) && ctype_digit(trim($anneeDemandee)) ? (int) trim($anneeDemandee) : 0);
        if (in_array($anneeNormalisee, $anneesDisponibles, true)) {
            $annee = $anneeNormalisee;
        } else {
            $erreurs[] = $prefixe . 'année de renouvellement invalide.';
            $annee = ycr_adhesion_annee_choisie(null, $date);
        }
    }
    $dateValidation = ycr_adhesion_date_reference($date)->format('Y-m-d');
    if ($nom === '') {
        $erreurs[] = $prefixe . 'nom obligatoire.';
    }
    if ($prenom === '') {
        $erreurs[] = $prefixe . 'prénom obligatoire.';
    }
    if ($nomNaissance === '') {
        $erreurs[] = $prefixe . 'nom de naissance obligatoire.';
    }
    if ($communeNaissance === '') {
        $erreurs[] = $prefixe . 'commune de naissance obligatoire.';
    }
    if ($sexe === '') {
        $erreurs[] = $prefixe . 'sexe obligatoire.';
    } elseif (!in_array($sexe, ycr_adhesion_sexes(), true)) {
        $erreurs[] = $prefixe . 'sexe invalide.';
        $sexe = '';
    }
    if ($nonLicencie && !in_array($activitePrincipale, ycr_adhesion_activites_principales(), true)) {
        $erreurs[] = $prefixe . 'activité principale invalide.';
        $activitePrincipale = 'Dériveur';
    }
    if ($nonLicencie && !in_array($typePratique, ycr_adhesion_types_pratique(), true)) {
        $erreurs[] = $prefixe . 'type de pratique invalide.';
        $typePratique = 'Loisir';
    }
    $dateValide = $naissance !== '';
    if (!$dateValide) {
        $erreurs[] = $prefixe . 'date de naissance invalide.';
    } else {
        $ts = strtotime($naissance . ' 00:00:00');
        if ($ts === false || $naissance > $dateValidation || (int) substr($naissance, 0, 4) < 1900) {
            $dateValide = false;
            $erreurs[] = $prefixe . 'date de naissance invalide.';
        }
    }
    if (!in_array($licencie, ['oui', 'non', 'primo'], true)) {
        $erreurs[] = $prefixe . 'réponse « déjà licencié » obligatoire.';
    }
    if (!$adresseNorm['designation_renseignee']) {
        $erreurs[] = $prefixe . 'numéro et libellé de la voie obligatoire.';
    }
    if ($cp === '') {
        $erreurs[] = $prefixe . 'code postal obligatoire.';
    }
    if ($ville === '') {
        $erreurs[] = $prefixe . 'localité obligatoire.';
    }
    if (!isset(ycr_adhesion_pays_liste()[$pays])) {
        $erreurs[] = $prefixe . 'pays invalide.';
        $pays = 'FR';
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $erreurs[] = $prefixe . 'adresse e-mail invalide.';
    }
    if (!$assuranceNotice) {
        $erreurs[] = $prefixe . 'attestation de prise de connaissance de la notice d\'assurance obligatoire.';
    }
    if ($navigue && !$accepteReglement) {
        $erreurs[] = $prefixe . 'acceptation du règlement intérieur obligatoire.';
    }

    $mineur = $dateValide && ycr_adhesion_est_jeune($naissance, $annee);
    $majeur = $dateValide && !$mineur;
    $responsableRequis = $mineur && $navigue;
    $urgenceApplicable = $majeur && $navigue;
    $regate = $mineur && $navigue && ycr_adhesion_bool($brut['regate'] ?? false);
    $centreSecu = $regate ? ycr_adhesion_texte($brut['centre_secu'] ?? '', 150) : '';
    $numeroSecu = $regate ? ycr_adhesion_texte($brut['numero_secu'] ?? '', 30) : '';
    $mutuelleNom = $regate ? ycr_adhesion_texte($brut['mutuelle_nom'] ?? '', 150) : '';
    $mutuelleNumero = $regate ? ycr_adhesion_texte($brut['mutuelle_numero'] ?? '', 100) : '';
    $regateAutoriseNavigation = $regate && ycr_adhesion_bool($brut['regate_autorise_navigation'] ?? false);
    $regateAutoriseMedical = $regate && ycr_adhesion_bool($brut['regate_autorise_medical'] ?? false);
    $regateAutoriseTransport = $regate && ycr_adhesion_bool($brut['regate_autorise_transport'] ?? false);
    $regateCertifieEpi = $regate && ycr_adhesion_bool($brut['regate_certifie_epi'] ?? false);
    if ($majeur && $telephoneMobile === '' && $telephoneFixe === '' && $telephonePro === '') {
        $erreurs[] = $prefixe . 'téléphone obligatoire (mobile, fixe ou professionnel).';
    }
    if ($majeur && $email === '') {
        $erreurs[] = $prefixe . 'adresse e-mail obligatoire.';
    }
    if ($responsableRequis) {
        if ($respNom === '' || $respPrenom === '') {
            $erreurs[] = $prefixe . 'nom et prénom du responsable légal obligatoires pour un mineur.';
        }
        if (!$respAdresseNorm['designation_renseignee']) {
            $erreurs[] = $prefixe . 'numéro et libellé de la voie du responsable légal obligatoire pour un mineur.';
        }
        if ($respCodePostal === '') {
            $erreurs[] = $prefixe . 'code postal du responsable légal obligatoire pour un mineur.';
        }
        if ($respVille === '') {
            $erreurs[] = $prefixe . 'localité du responsable légal obligatoire pour un mineur.';
        }
        if (!isset(ycr_adhesion_pays_liste()[$respPays])) {
            $erreurs[] = $prefixe . 'pays du responsable légal invalide.';
            $respPays = 'FR';
        }
        if ($respEmail === '') {
            $erreurs[] = $prefixe . 'adresse e-mail du responsable légal obligatoire pour un mineur.';
        } elseif (!filter_var($respEmail, FILTER_VALIDATE_EMAIL)) {
            $erreurs[] = $prefixe . 'adresse e-mail du responsable légal invalide.';
        }
        if ($respTelephoneMobile === '' && $respTelephoneFixe === '' && $respTelephonePro === '') {
            $erreurs[] = $prefixe . 'téléphone du responsable légal obligatoire pour un mineur (mobile, fixe ou professionnel).';
        }
        if (!$mineurAutoriseSoinsUrgence) {
            $erreurs[] = $prefixe . 'autorisation d\'interventions et de soins médicaux d\'urgence obligatoire pour un mineur.';
        }
    }

    if ($regate) {
        if ($centreSecu === '') {
            $erreurs[] = $prefixe . 'centre de sécurité sociale obligatoire pour la régate.';
        }
        if ($numeroSecu === '') {
            $erreurs[] = $prefixe . 'numéro de sécurité sociale obligatoire pour la régate.';
        }
        if ($mutuelleNom === '') {
            $erreurs[] = $prefixe . 'nom de la mutuelle obligatoire pour la régate.';
        }
        if ($mutuelleNumero === '') {
            $erreurs[] = $prefixe . 'numéro de contrat de mutuelle obligatoire pour la régate.';
        }
        if ($mineur && !$regateAutoriseNavigation) {
            $erreurs[] = $prefixe . 'autorisation d\'entraînement et de régate obligatoire.';
        }
        if ($mineur && !$regateAutoriseMedical) {
            $erreurs[] = $prefixe . 'autorisation d\'intervention médicale obligatoire pour la régate.';
        }
        if ($mineur && !$regateAutoriseTransport) {
            $erreurs[] = $prefixe . 'autorisation de transport obligatoire pour la régate.';
        }
        if ($mineur && !$regateCertifieEpi) {
            $erreurs[] = $prefixe . 'attestation de conformité de l\'E.P.I obligatoire pour la régate.';
        }
    }

    return [
        'annee' => $annee,
        'first_name' => $prenom,
        'last_name' => $nom,
        'sexe' => $sexe,
        'nom_naissance' => $nomNaissance,
        'commune_naissance' => $communeNaissance,
        'birthdate' => $naissance,
        'activite_principale' => $activitePrincipale,
        'type_pratique' => $typePratique,
        'pratique_corporative' => $pratiqueCorporative,
        'situation_handicap' => $situationHandicap,
        'utilisation_adresse' => $utilisationAdresse,
        'licencie' => $licencie,
        'numero_licence' => $numeroLicence,
        'navigue' => $navigue,
        'ecole_voile' => $ecole,
        'senior_semestre_1' => $senior1,
        'senior_semestre_2' => $senior2,
        'regate' => $regate,
        'centre_secu' => $centreSecu,
        'numero_secu' => $numeroSecu,
        'mutuelle_nom' => $mutuelleNom,
        'mutuelle_numero' => $mutuelleNumero,
        'regate_autorise_navigation' => $mineur && $regateAutoriseNavigation,
        'regate_autorise_medical' => $mineur && $regateAutoriseMedical,
        'regate_autorise_transport' => $mineur && $regateAutoriseTransport,
        'regate_certifie_epi' => $mineur && $regateCertifieEpi,
        'adresse_complement_1' => $adresseNorm['complement_1'],
        'adresse_complement_2' => $adresseNorm['complement_2'],
        'adresse_voie' => $adresseNorm['voie'],
        'adresse_bp_lieu_dit' => $adresseNorm['bp_lieu_dit'],
        'adresse' => $adresse,
        'code_postal' => $cp,
        'ville' => $ville,
        'pays' => $pays,
        'telephone_mobile' => $telephoneMobile,
        'telephone_fixe' => $telephoneFixe,
        'telephone_pro' => $telephonePro,
        'email' => $email,
        'urgence_nom' => $urgenceApplicable ? $urgenceNom : '',
        'urgence_prenom' => $urgenceApplicable ? $urgencePrenom : '',
        'urgence_tel' => $urgenceApplicable ? $urgenceTel : '',
        'urgence_lien_familial' => $urgenceApplicable ? $urgenceLienFamilial : '',
        'responsable_nom' => $responsableRequis ? $respNom : '',
        'responsable_prenom' => $responsableRequis ? $respPrenom : '',
        'responsable_adresse_complement_1' => $responsableRequis ? $respAdresseNorm['complement_1'] : '',
        'responsable_adresse_complement_2' => $responsableRequis ? $respAdresseNorm['complement_2'] : '',
        'responsable_adresse_voie' => $responsableRequis ? $respAdresseNorm['voie'] : '',
        'responsable_adresse_bp_lieu_dit' => $responsableRequis ? $respAdresseNorm['bp_lieu_dit'] : '',
        'responsable_adresse' => $responsableRequis ? $respAdresse : '',
        'responsable_code_postal' => $responsableRequis ? $respCodePostal : '',
        'responsable_ville' => $responsableRequis ? $respVille : '',
        'responsable_pays' => $responsableRequis ? $respPays : '',
        'responsable_email' => $responsableRequis ? $respEmail : '',
        'responsable_telephone_mobile' => $responsableRequis ? $respTelephoneMobile : '',
        'responsable_telephone_fixe' => $responsableRequis ? $respTelephoneFixe : '',
        'responsable_telephone_pro' => $responsableRequis ? $respTelephonePro : '',
        'mineur' => $mineur,
        'assurance_notice' => $assuranceNotice,
        'accepte_reglement' => $accepteReglement,
        'mineur_autorise_soins_urgence' => $responsableRequis && $mineurAutoriseSoinsUrgence,
        'mineur_autorise_sortie_seul' => $mineur && $mineurAutoriseSortieSeul,
        'droit_image' => $droitImage,
    ];
}

function ycr_adhesion_signature_requise(array $participant): bool
{
    return empty($participant['mineur']) || !empty($participant['navigue']);
}

function ycr_adhesion_signature_libelle(array $participant): string
{
    return !empty($participant['mineur']) ? 'Signature du responsable légal' : 'Signature du participant';
}

function ycr_adhesion_urgence_applicable(array $participant): bool
{
    return empty($participant['mineur']) && !empty($participant['navigue']);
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
 * Catalogue des aides externes acceptées sur le panier.
 */
function ycr_adhesion_aides_catalogue(): array
{
    return [
        'atouts_normandie' => [
            'libelle' => 'Aide Atouts Normandie',
            'montant_cents' => 3000,
            'regex_numero' => '/^[A-Z]{2}[0-9]{5}[A-Z]{3}$/',
            'regex_code' => '/^[0-9]{4}$/',
        ],
        'pass_sport' => [
            'libelle' => 'Aide Pass Sport',
            'montant_cents' => 5000,
            'regex_numero' => '/^(?:[0-9]{2}|YY)-[A-Z]{4}-[A-Z]{4}$/',
        ],
    ];
}

/**
 * Valide et normalise les aides facultatives saisies sur la commande.
 */
function ycr_adhesion_normaliser_aides($brut, array &$erreurs): array
{
    $aides = [
        'atouts_normandie' => null,
        'pass_sport' => null,
    ];
    if ($brut === null || $brut === '') {
        return $aides;
    }
    if (!is_array($brut)) {
        $erreurs[] = 'Aides : données invalides.';
        return $aides;
    }

    $atoutsBrut = $brut['atouts_normandie'] ?? null;
    if (is_array($atoutsBrut)) {
        $atoutsNumero = strtoupper(trim((string) ($atoutsBrut['numero'] ?? '')));
        $atoutsCode = trim((string) ($atoutsBrut['code'] ?? ''));
        if ($atoutsNumero !== '' || $atoutsCode !== '') {
            $atoutsValide = true;
            if ($atoutsNumero === '') {
                $erreurs[] = 'Atouts Normandie : numéro obligatoire lorsque le code à 4 chiffres est renseigné.';
                $atoutsValide = false;
            } elseif (!preg_match(ycr_adhesion_aides_catalogue()['atouts_normandie']['regex_numero'], $atoutsNumero)) {
                $erreurs[] = 'Atouts Normandie : numéro invalide (2 lettres, 5 chiffres, 3 lettres).';
                $atoutsValide = false;
            }
            if ($atoutsCode === '') {
                $erreurs[] = 'Atouts Normandie : code à 4 chiffres obligatoire lorsque le numéro est renseigné.';
                $atoutsValide = false;
            } elseif (!preg_match(ycr_adhesion_aides_catalogue()['atouts_normandie']['regex_code'], $atoutsCode)) {
                $erreurs[] = 'Atouts Normandie : code à 4 chiffres invalide.';
                $atoutsValide = false;
            }
            if ($atoutsValide) {
                $aides['atouts_normandie'] = [
                    'numero' => $atoutsNumero,
                    'code' => $atoutsCode,
                ];
            }
        }
    } elseif ($atoutsBrut !== null && $atoutsBrut !== '') {
        $erreurs[] = 'Atouts Normandie : données invalides.';
    }

    $passBrut = $brut['pass_sport'] ?? null;
    if (is_array($passBrut)) {
        $passNumero = strtoupper(trim((string) ($passBrut['numero'] ?? '')));
        if ($passNumero !== '') {
            if (!preg_match(ycr_adhesion_aides_catalogue()['pass_sport']['regex_numero'], $passNumero)) {
                $erreurs[] = 'Pass Sport : numéro invalide (format attendu : YY-XXXX-XXXX, par exemple 26-ABCD-EFGH).';
            } else {
                $aides['pass_sport'] = ['numero' => $passNumero];
            }
        }
    } elseif ($passBrut !== null && $passBrut !== '') {
        $erreurs[] = 'Pass Sport : données invalides.';
    }

    return $aides;
}

/**
 * Calcule le panier complet (montants en centimes) à partir des participants normalisés.
 */
function ycr_adhesion_calculer_panier(array $participants, int $annee, int $donCents = 0, ?DateTimeImmutable $date = null, array $aides = []): array
{
    $t = ycr_adhesion_tarifs_cents();
    $dateReference = ycr_adhesion_date_reference($date);
    $typesReduits = [
        'cotisation' => true,
        'cotisation_familiale' => true,
        'ecole' => true,
        'ecole_familiale' => true,
        'senior' => true,
    ];
    $navigants = 0;
    $ecoliens = 0;
    $groupes = [];
    foreach ($participants as $p) {
        if (!empty($p['navigue'])) {
            $navigants++;
            $anneeParticipant = (int) ($p['annee'] ?? $annee);
            if (!isset($groupes[$anneeParticipant])) {
                $groupes[$anneeParticipant] = ['navigants' => 0, 'ecoliens' => 0];
            }
            $groupes[$anneeParticipant]['navigants']++;
            if (!empty($p['ecole_voile'])) {
                $ecoliens++;
                $groupes[$anneeParticipant]['ecoliens']++;
            }
        }
    }
    ksort($groupes);
    $familleCotisation = false;
    $familleEcole = false;
    foreach ($groupes as $groupe) {
        if ($groupe['navigants'] >= 3) {
            $familleCotisation = true;
        }
        if ($groupe['ecoliens'] >= 3) {
            $familleEcole = true;
        }
    }
    $lignes = [];
    $reductions = [];
    $ajouter = function (string $type, $participant, string $libelle, int $montantPlein, int $anneeLigne, bool $eligible = true) use (&$lignes, &$reductions, $dateReference, $typesReduits) {
        $reduction = ($eligible && isset($typesReduits[$type]))
            ? ycr_adhesion_taux_reduction($anneeLigne, $dateReference)
            : 0;
        $tauxDuTarif = 100 - $reduction;
        $montant = $montantPlein;
        if ($reduction > 0) {
            $montant = (int) round($montantPlein * $tauxDuTarif / 100);
            $libelle .= ' — tarif réduit ' . $tauxDuTarif . ' %';
            if (!isset($reductions[$anneeLigne])) {
                $reductions[$anneeLigne] = [
                    'annee' => $anneeLigne,
                    'pourcentage' => $reduction,
                    'taux_du_tarif' => $tauxDuTarif,
                    'date_reference' => $dateReference->format('Y-m-d'),
                    'libelle' => 'Réduction fin de saison ' . $anneeLigne . ' : vous réglez ' . $tauxDuTarif . ' % du tarif de la cotisation et des prestations.',
                ];
            }
        }
        $lignes[] = [
            'type' => $type,
            'participant' => $participant,
            'annee' => $anneeLigne,
            'libelle' => $libelle,
            'montant_cents' => $montant,
            'montant_plein_cents' => $montantPlein,
            'reduction_pourcentage' => $reduction,
        ];
    };

    foreach ($participants as $i => $p) {
        $anneeParticipant = (int) ($p['annee'] ?? $annee);
        $groupe = $groupes[$anneeParticipant] ?? ['navigants' => 0, 'ecoliens' => 0];
        $familleCotisationAnnee = $groupe['navigants'] >= 3;
        $familleEcoleAnnee = $groupe['ecoliens'] >= 3;
        $nomComplet = trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''));
        $suffixe = $nomComplet !== '' ? ' — ' . $nomComplet : '';
        $jeune = ycr_adhesion_est_jeune((string) ($p['birthdate'] ?? ''), $anneeParticipant);
        $cotisant = !empty($p['navigue']);

        if (($p['licencie'] ?? '') === 'non') {
            $ajouter(
                'licence',
                $i,
                ($jeune ? 'Licence annuelle jeune' : 'Licence annuelle adulte') . ' ' . $anneeParticipant . $suffixe,
                $jeune ? $t['licence_jeune'] : $t['licence_adulte'],
                $anneeParticipant,
                false
            );
        }

        if ($cotisant) {
            if (!$familleCotisationAnnee) {
                $ajouter('cotisation', $i, 'Cotisation individuelle voile ' . $anneeParticipant . $suffixe, $t['cotisation_individuelle'], $anneeParticipant);
            }
            if (!empty($p['ecole_voile']) && !$familleEcoleAnnee) {
                $ajouter('ecole', $i, 'École de voile / École de sport et compétition (samedi ou mercredi) — prestation annuelle ' . $anneeParticipant . $suffixe, $t['ecole_individuelle'], $anneeParticipant);
            }
            $semestres = [];
            if (!empty($p['senior_semestre_1'])) {
                $semestres[] = '1er semestre';
            }
            if (!empty($p['senior_semestre_2'])) {
                $semestres[] = '2nd semestre';
            }
            if ($semestres) {
                $ajouter('senior', $i, 'Voile sénior ' . $anneeParticipant . ' — ' . implode(' et ', $semestres) . $suffixe, $t['senior_semestre'] * count($semestres), $anneeParticipant);
            }
        }
    }

    foreach ($groupes as $anneeGroupe => $groupe) {
        if ($groupe['navigants'] >= 3) {
            $ajouter('cotisation_familiale', null, 'Cotisation familiale voile ' . $anneeGroupe . ' (3 personnes ou plus)', $t['cotisation_familiale'], (int) $anneeGroupe, $groupe['navigants'] > 0);
        }
        if ($groupe['ecoliens'] >= 3) {
            $ajouter('ecole_familiale', null, 'École de voile ' . $anneeGroupe . ' — prestation familiale (3 personnes ou plus)', $t['ecole_familiale'], (int) $anneeGroupe, $groupe['ecoliens'] > 0);
        }
    }
    if ($donCents > 0) {
        $ajouter('don', null, 'Don supplémentaire au club', $donCents, $annee, false);
    }

    $totalAvantAides = 0;
    $sousTotaux = [];
    foreach ($lignes as $ligne) {
        $totalAvantAides += (int) $ligne['montant_cents'];
        $type = $ligne['type'];
        if (!isset($sousTotaux[$type])) {
            $sousTotaux[$type] = 0;
        }
        $sousTotaux[$type] += (int) $ligne['montant_cents'];
    }

    $catalogueAides = ycr_adhesion_aides_catalogue();
    $aidesAppliquees = [
        'atouts_normandie' => null,
        'pass_sport' => null,
        'montant_nominal_cents' => 0,
        'montant_cents' => 0,
    ];
    $resteEligible = max(0, $totalAvantAides - ($donCents > 0 ? $donCents : 0));
    foreach (['atouts_normandie', 'pass_sport'] as $cleAide) {
        if (empty($aides[$cleAide]) || !is_array($aides[$cleAide])) {
            continue;
        }
        $catalogue = $catalogueAides[$cleAide];
        $nominal = (int) $catalogue['montant_cents'];
        $applique = min($nominal, $resteEligible);
        $detail = $aides[$cleAide];
        $detail['montant_nominal_cents'] = $nominal;
        $detail['montant_cents'] = $applique;
        $aidesAppliquees[$cleAide] = $detail;
        $aidesAppliquees['montant_nominal_cents'] += $nominal;
        $aidesAppliquees['montant_cents'] += $applique;
        if ($applique > 0) {
            $libelleAide = $catalogue['libelle'] . ($applique < $nominal ? ' (plafonnée au panier)' : '');
            $lignes[] = [
                'type' => 'aide_' . $cleAide,
                'participant' => null,
                'libelle' => $libelleAide,
                'montant_cents' => -$applique,
                'montant_plein_cents' => -$applique,
                'annee' => null,
                'reduction_pourcentage' => 0,
            ];
            $sousTotaux['aide_' . $cleAide] = -$applique;
        }
        $resteEligible -= $applique;
    }

    $total = $totalAvantAides - $aidesAppliquees['montant_cents'];
    ksort($reductions);

    return [
        'lignes' => $lignes,
        'total_cents' => $total,
        'total_avant_aides_cents' => $totalAvantAides,
        'famille_cotisation' => $familleCotisation,
        'famille_ecole' => $familleEcole,
        'navigants' => $navigants,
        'ecoliens' => $ecoliens,
        'annees' => array_map('intval', array_keys($groupes)),
        'don_cents' => $donCents > 0 ? $donCents : 0,
        'sous_totaux' => $sousTotaux,
        'date_reference' => $dateReference->format('Y-m-d'),
        'reductions' => array_values($reductions),
        'aides' => $aidesAppliquees,
    ];
}

function ycr_adhesion_annees_order(array $order): array
{
    $annees = [];
    foreach (($order['participants'] ?? []) as $participant) {
        if (is_array($participant)) {
            $annee = (int) ($participant['annee'] ?? $order['year'] ?? 0);
            if ($annee > 0) {
                $annees[$annee] = $annee;
            }
        }
    }
    if (!$annees && !empty($order['year'])) {
        $annees[(int) $order['year']] = (int) $order['year'];
    }
    sort($annees);
    return array_values($annees);
}

function ycr_adhesion_libelle_annees_order(array $order): string
{
    $annees = ycr_adhesion_annees_order($order);
    return $annees ? implode(' / ', array_map('strval', $annees)) : '';
}

function ycr_adhesion_mutuelle_champs(array $participant): array
{
    $nom = trim((string) ($participant['mutuelle_nom'] ?? ''));
    $numero = trim((string) ($participant['mutuelle_numero'] ?? ''));
    if ($nom === '' && $numero === '') {
        $nom = trim((string) ($participant['mutuelle'] ?? ''));
    }
    return [$nom, $numero];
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

function ycr_adhesion_document_slots(): array
{
    return [
        'document' => [
            'label' => 'Certificat médical ou questionnaire santé',
            'prefix' => 'document',
        ],
        'fiche_sanitaire' => [
            'label' => 'Fiche sanitaire de liaison',
            'prefix' => 'fiche-sanitaire',
        ],
        'cni_responsable' => [
            'label' => 'Photocopie de la carte d\'identité du responsable légal',
            'prefix' => 'cni-responsable',
        ],
    ];
}

function ycr_adhesion_document_du_participant(array $participant, string $slot): ?array
{
    $document = $slot === 'document'
        ? ($participant['document'] ?? null)
        : ($participant['regate_documents'][$slot] ?? null);
    return is_array($document) && !empty($document['file']) ? $document : null;
}

function ycr_adhesion_enregistrer_document(array $fichier, string $orderDir, int $index, string $slot = 'document'): array
{
    $slots = ycr_adhesion_document_slots();
    if (!isset($slots[$slot])) {
        throw new YcrAdhesionErreur('Document invalide.');
    }
    $libelle = $slots[$slot]['label'];
    $principal = $slot === 'document';
    $max = 5 * 1024 * 1024;
    if (!isset($fichier['error']) || is_array($fichier['error'])) {
        throw new YcrAdhesionErreur($principal
            ? 'Document manquant pour le participant ' . ($index + 1) . '.'
            : $libelle . ' obligatoire pour le participant ' . ($index + 1) . '.');
    }
    if ((int) $fichier['error'] === UPLOAD_ERR_NO_FILE) {
        throw new YcrAdhesionErreur($libelle . ' obligatoire pour le participant ' . ($index + 1) . '.');
    }
    if ((int) $fichier['error'] !== UPLOAD_ERR_OK) {
        throw new YcrAdhesionErreur($principal
            ? 'Le document du participant ' . ($index + 1) . ' n\'a pas pu être transféré (taille maximale : 5 Mo).'
            : 'Le fichier « ' . $libelle . ' » du participant ' . ($index + 1) . ' n\'a pas pu être transféré (taille maximale : 5 Mo).');
    }
    $tmp = (string) ($fichier['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new YcrAdhesionErreur($principal
            ? 'Document invalide pour le participant ' . ($index + 1) . '.'
            : 'Fichier « ' . $libelle . ' » invalide pour le participant ' . ($index + 1) . '.');
    }
    $taille = (int) ($fichier['size'] ?? 0);
    if ($taille <= 0 || $taille > $max) {
        throw new YcrAdhesionErreur($principal
            ? 'Le document du participant ' . ($index + 1) . ' dépasse 5 Mo.'
            : 'Le fichier « ' . $libelle . ' » du participant ' . ($index + 1) . ' dépasse 5 Mo.');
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
        throw new YcrAdhesionErreur($principal
            ? 'Format du document du participant ' . ($index + 1) . ' non accepté (PDF, JPG ou PNG uniquement).'
            : 'Format du fichier « ' . $libelle . ' » du participant ' . ($index + 1) . ' non accepté (PDF, JPG ou PNG uniquement).');
    }
    $dossier = $orderDir . '/docs';
    if (!is_dir($dossier) && !@mkdir($dossier, 0700, true) && !is_dir($dossier)) {
        throw new YcrAdhesionErreur('Impossible d\'enregistrer le document.');
    }
    $nomFichier = $principal ? (string) $index : $index . '-' . $slots[$slot]['prefix'];
    $relatif = 'docs/' . $nomFichier . '.' . $ext;
    if (!move_uploaded_file($tmp, $orderDir . '/' . $relatif)) {
        throw new YcrAdhesionErreur($principal
            ? 'Impossible d\'enregistrer le document du participant ' . ($index + 1) . '.'
            : 'Impossible d\'enregistrer le fichier « ' . $libelle . ' » du participant ' . ($index + 1) . '.');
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

function ycr_adhesion_signer_document(string $orderId, int $index, int $expiration, string $slot = 'document'): string
{
    $charge = $orderId . '|' . $index . '|' . $expiration;
    if ($slot !== 'document') {
        $charge .= '|' . $slot;
    }
    return hash_hmac('sha256', $charge, ycr_adhesion_secret());
}

function ycr_adhesion_doc_url(string $orderId, int $index, $ttlJours = null, string $slot = 'document'): string
{
    $slots = ycr_adhesion_document_slots();
    if (!isset($slots[$slot])) {
        throw new YcrAdhesionErreur('Document invalide.');
    }
    $config = ycr_adhesion_config();
    if ($ttlJours === null) {
        $ttlJours = (int) ($config['adhesion_doc_ttl_days'] ?? 90);
    }
    if ($ttlJours < 1) {
        $ttlJours = 90;
    }
    $expiration = time() + $ttlJours * 86400;
    $token = ycr_adhesion_signer_document($orderId, $index, $expiration, $slot);
    $url = ycr_adhesion_site_url() . '/adhesion-doc.php?o=' . rawurlencode($orderId)
        . '&i=' . $index . '&e=' . $expiration . '&t=' . $token;
    if ($slot !== 'document') {
        $url .= '&type=' . rawurlencode($slot);
    }
    return $url;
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
    $itemName = 'Adhésion YCRouen76 ' . ycr_adhesion_libelle_annees_order($order) . ' - ' . (string) $order['ref'] . ($don > 0 ? ' + don' : '');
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
            'country' => ycr_adhesion_pays_code3((string) ($participant['pays'] ?? 'FR')),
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
    $nb = count($participants);
    $planPaiement = ycr_adhesion_plan_commande($order);

    $pdf = new FPDF('P', 'mm', 'A4');
    $pdf->SetMargins(15, 18, 15);
    $pdf->SetAutoPageBreak(true, 14);
    $pdf->SetTitle(ycr_adhesion_pdf_texte('Adhésion YCRouen76 - ' . $order['ref']));
    $pdf->SetAuthor('YCRouen76');

    foreach ($participants as $i => $p) {
        $annee = (int) ($p['annee'] ?? $order['year'] ?? 0);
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
            $pdf->SetLeftMargin(67);
            $pdf->MultiCell(128, 5, ycr_adhesion_pdf_texte($valeur), 0, 'L');
            $pdf->SetLeftMargin(15);
            $pdf->SetX(15);
        };

        $statutAge = !empty($p['mineur'])
            ? 'Mineur au 1er janvier ' . $annee . ' (tarif jeune)'
            : 'Majeur au 1er janvier ' . $annee;
        $ligne('Nom et prénom', $p['first_name'] . ' ' . $p['last_name']);
        $ligne('Sexe', trim((string) ($p['sexe'] ?? '')) !== '' ? (string) $p['sexe'] : 'Non renseigné');
        $ligne('Nom de naissance', trim((string) ($p['nom_naissance'] ?? '')) !== '' ? (string) $p['nom_naissance'] : 'Non renseigné');
        $ligne('Date de naissance', ycr_adhesion_date_fr($p['birthdate']) . ' - ' . $statutAge);
        $ligne('Commune de naissance', trim((string) ($p['commune_naissance'] ?? '')) !== '' ? (string) $p['commune_naissance'] : 'Non renseigné');
        $ligne('Activité principale', (string) ($p['activite_principale'] ?? 'Dériveur'));
        $ligne('Type de pratique', (string) ($p['type_pratique'] ?? 'Loisir'));
        $ligne('Pratique corporative', !empty($p['pratique_corporative']) && $p['pratique_corporative'] !== 'non' ? 'Oui' : 'Non');
        $ligne('En situation de handicap', (string) ($p['situation_handicap'] ?? 'non') === 'oui' ? 'Oui' : 'Non');
        $ligne('Utilisation de l\'adresse', (string) ($p['utilisation_adresse'] ?? 'non') === 'oui' ? 'Oui' : 'Non');
        $ligne('Statut licence', ycr_adhesion_libelle_licencie((string) $p['licencie']));
        $numeroLicence = trim((string) ($p['numero_licence'] ?? ''));
        $ligne('N° de licence', $numeroLicence !== '' ? $numeroLicence : 'Non renseigné');
        $ligne('Souhaite naviguer', !empty($p['navigue']) ? 'Oui' : 'Non');
        $ligne('Adresse', (string) ($p['adresse'] ?? ''));
        $ligne('Code postal / localité', trim((string) ($p['code_postal'] ?? '') . ' ' . (string) ($p['ville'] ?? '')));
        $ligne('Pays', ycr_adhesion_pays_libelle((string) ($p['pays'] ?? 'FR')));
        $telephones = ycr_adhesion_telephones_participant($p);
        if (!$telephones) {
            $ligne('Téléphone', 'Non renseigné');
        } else {
            foreach ($telephones as $libelleTelephone => $valeurTelephone) {
                $ligne($libelleTelephone, $valeurTelephone);
            }
        }
        $email = trim((string) ($p['email'] ?? ''));
        $ligne('E-mail', $email !== '' ? $email : 'Non renseigné');
        $ligne('Notice d\'assurance', !empty($p['assurance_notice']) ? 'Attestée - notice et intérêt des garanties complémentaires' : 'Non attestée');
        if (!empty($p['navigue'])) {
            $ligne('Règlement intérieur', !empty($p['accepte_reglement']) ? 'Accepté' : 'Non accepté');
        }
        if (!empty($p['mineur']) && !empty($p['navigue'])) {
            $ligne('Responsable légal', trim((string) $p['responsable_prenom'] . ' ' . (string) $p['responsable_nom']));
            $ligne('Adresse du responsable', (string) ($p['responsable_adresse'] ?? ''));
            $ligne('CP / localité du responsable', trim((string) ($p['responsable_code_postal'] ?? '') . ' ' . (string) ($p['responsable_ville'] ?? '')));
            $ligne('Pays du responsable', ycr_adhesion_pays_libelle((string) ($p['responsable_pays'] ?? 'FR')));
            $telephonesResponsable = ycr_adhesion_telephones_responsable($p);
            if (!$telephonesResponsable) {
                $ligne('Téléphone du responsable', 'Non renseigné');
            } else {
                foreach ($telephonesResponsable as $libelleTelephone => $valeurTelephone) {
                    $libelleResponsable = $libelleTelephone === 'Téléphone' ? 'Téléphone du responsable' : $libelleTelephone . ' du responsable';
                    $ligne($libelleResponsable, $valeurTelephone);
                }
            }
            $ligne('E-mail du responsable', (string) ($p['responsable_email'] ?? ''));
            $ligne('Soins d\'urgence', !empty($p['mineur_autorise_soins_urgence']) ? 'Autorisés (transport hospitalier inclus)' : 'Non autorisés');
            if (!empty($p['navigue'])) {
                $ligne('Sortie seul(e)', !empty($p['mineur_autorise_sortie_seul']) ? 'Autorisée' : 'Non autorisée');
            }
        }
        $urgenceNomComplet = trim((string) ($p['urgence_prenom'] ?? '') . ' ' . (string) ($p['urgence_nom'] ?? ''));
        $urgenceTel = trim((string) ($p['urgence_tel'] ?? ''));
        $urgenceValeur = trim($urgenceNomComplet . ($urgenceTel !== '' ? ' - ' . $urgenceTel : ''));
        $lienFamilial = trim((string) ($p['urgence_lien_familial'] ?? ''));
        if (ycr_adhesion_urgence_applicable($p) || $urgenceValeur !== '' || $lienFamilial !== '') {
            $ligne('Contact d\'urgence', $urgenceValeur !== '' ? $urgenceValeur : 'Non renseigné');
            if ($urgenceValeur !== '' || $lienFamilial !== '') {
                $ligne('Lien familial (contact d\'urgence)', $lienFamilial !== '' ? $lienFamilial : 'Non renseigné');
            }
        }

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
            if (!empty($p['regate'])) {
                $options[] = 'Régate';
            }
            $ligne('Options', $options ? implode(' ; ', $options) : 'Aucune');
        }

        if (!empty($p['regate'])) {
            $secu = trim((string) ($p['centre_secu'] ?? ''));
            $numeroSecu = trim((string) ($p['numero_secu'] ?? ''));
            $ligne('Sécurité sociale', trim($secu . ($numeroSecu !== '' ? ' - n° ' . $numeroSecu : '')));
            $mutuelleChamps = ycr_adhesion_mutuelle_champs($p);
            $ligne('Nom de la mutuelle', $mutuelleChamps[0]);
            $ligne('Numéro de contrat', $mutuelleChamps[1]);

            if (!empty($p['mineur'])) {
            $autorisations = [];
            if (!empty($p['regate_autorise_navigation'])) {
                $autorisations[] = 'entraînement/régate';
            }
            if (!empty($p['regate_autorise_medical'])) {
                $autorisations[] = 'intervention médicale';
            }
            if (!empty($p['regate_autorise_transport'])) {
                $autorisations[] = 'transport';
            }
            if (!empty($p['regate_certifie_epi'])) {
                $autorisations[] = 'conformité E.P.I';
            }
            $ligne('Autorisations régate', $autorisations ? 'Oui : ' . implode(', ', $autorisations) : 'Non');
            }
        }

        if (!empty($p['navigue'])) {
            $ligne('Droit à l\'image', !empty($p['droit_image']) ? 'Oui - autorisation accordée' : 'Non - refus');
            if (!empty($p['droit_image'])) {
                $pdf->SetFont('Helvetica', 'I', 7.5);
                $pdf->MultiCell(0, 4, ycr_adhesion_pdf_texte('J\'autorise l\'utilisation et/ou la diffusion par le club de photos ou vidéos représentant clairement l\'adhérent, notamment sur le site internet et les réseaux sociaux de l\'association.'), 0, 1);
                $pdf->SetFont('Helvetica', '', 9);
            }
        }

        if (!empty($p['regate'])) {
            $piecesRegateTexte = 'Fiche sanitaire de liaison';
            if (!empty($p['mineur'])) {
                $piecesRegateTexte .= ' et CNI du responsable légal';
            }
            $ligne('Pièces régate', $piecesRegateTexte . ' (liens privés dans l\'e-mail)');
        }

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
            $donAffiche = false;
            foreach ($pricing['lignes'] as $lignePrix) {
                if ($lignePrix['participant'] === null) {
                    $typeLigne = (string) ($lignePrix['type'] ?? '');
                    $anneeLigne = (int) ($lignePrix['annee'] ?? 0);
                    if ($typeLigne !== 'don' && $anneeLigne > 0 && $anneeLigne !== $annee) {
                        continue;
                    }
                    if ($typeLigne === 'don') {
                        if ($donAffiche) {
                            continue;
                        }
                        $donAffiche = true;
                    }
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
        if ($i === 0) {
            foreach (($pricing['reductions'] ?? []) as $reduction) {
                if (empty($reduction['libelle'])) {
                    continue;
                }
                $pdf->SetFont('Helvetica', 'I', 8);
                $pdf->MultiCell(0, 4, ycr_adhesion_pdf_texte((string) $reduction['libelle']), 0, 'L');
                $pdf->SetFont('Helvetica', 'B', 9);
            }
        }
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

        if (ycr_adhesion_signature_requise($p)) {
            if ($pdf->GetY() > 238) {
                $pdf->AddPage();
            }
            $pdf->Ln(4);
            $ySignature = max($pdf->GetY(), 225);
            $pdf->SetFont('Helvetica', 'B', 9);
            $pdf->SetXY(15, $ySignature);
            $pdf->Cell(80, 5, ycr_adhesion_pdf_texte(ycr_adhesion_signature_libelle($p)), 0, 1);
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
        } else {
            if ($pdf->GetY() > 262) {
                $pdf->AddPage();
            }
            $pdf->Ln(4);
            $pdf->SetFont('Helvetica', 'I', 8);
            $pdf->MultiCell(0, 4, ycr_adhesion_pdf_texte('Aucune signature requise pour ce participant.'), 0, 'L');
        }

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

function ycr_adhesion_a_dossier_coureur(array $order): bool
{
    foreach (($order['participants'] ?? []) as $participant) {
        if (is_array($participant) && !empty($participant['regate'])) {
            return true;
        }
    }
    return false;
}

function ycr_adhesion_chemin_pdf_dossier_coureur(array $order): string
{
    $nom = 'dossier-coureur-' . (string) ($order['ref'] ?? '') . '.pdf';
    $nom = preg_replace('/[^A-Za-z0-9._-]/', '-', $nom);
    return ycr_adhesion_order_dir((string) $order['id']) . '/' . $nom;
}

function ycr_adhesion_generer_pdf_dossier_coureur(array $order, string $cheminPdf)
{
    $orderDir = ycr_adhesion_order_dir((string) $order['id']);
    $participants = [];
    foreach (($order['participants'] ?? []) as $participant) {
        if (is_array($participant) && !empty($participant['regate'])) {
            $participants[] = $participant;
        }
    }
    if (!$participants) {
        throw new YcrAdhesionErreur('Aucun dossier coureur à générer.');
    }

    $ref = (string) $order['ref'];
    $nb = count($participants);
    $slotsDocuments = ycr_adhesion_document_slots();

    $pdf = new FPDF('P', 'mm', 'A4');
    $pdf->SetMargins(15, 18, 15);
    $pdf->SetAutoPageBreak(true, 14);
    $pdf->SetTitle(ycr_adhesion_pdf_texte('Dossier coureur YCRouen76 - ' . $ref));
    $pdf->SetAuthor('YCRouen76');

    foreach ($participants as $i => $p) {
        $annee = (int) ($p['annee'] ?? $order['year'] ?? 0);
        $pdf->AddPage();
        $pdf->SetFillColor(11, 58, 93);
        $pdf->Rect(0, 0, 210, 18, 'F');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->SetXY(15, 4);
        $pdf->Cell(122, 9, ycr_adhesion_pdf_texte('YCRouen76 - Dossier coureur ' . $annee), 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->SetXY(137, 4);
        $pdf->Cell(58, 9, ycr_adhesion_pdf_texte('Réf. ' . $ref), 0, 0, 'R');

        $pdf->SetTextColor(34, 49, 58);
        $pdf->SetY(23);
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->Cell(0, 7, ycr_adhesion_pdf_texte('Dossier coureur ' . ($i + 1) . ' / ' . $nb), 0, 1);
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->Cell(0, 7, ycr_adhesion_pdf_texte($p['first_name'] . ' ' . strtoupper($p['last_name'])), 0, 1);

        $ligne = function (string $label, string $valeur) use ($pdf) {
            $pdf->SetFont('Helvetica', 'B', 8.5);
            $pdf->Cell(58, 5, ycr_adhesion_pdf_texte($label), 0, 0);
            $pdf->SetFont('Helvetica', '', 8.5);
            $pdf->SetLeftMargin(73);
            $pdf->MultiCell(122, 5, ycr_adhesion_pdf_texte($valeur !== '' ? $valeur : 'Non renseigné'), 0, 'L');
            $pdf->SetLeftMargin(15);
            $pdf->SetX(15);
        };
        $section = function (string $titre) use ($pdf) {
            $pdf->Ln(1.5);
            $pdf->SetFont('Helvetica', 'B', 9.5);
            $pdf->SetTextColor(11, 58, 93);
            $pdf->Cell(0, 5, ycr_adhesion_pdf_texte($titre), 0, 1);
            $pdf->SetTextColor(34, 49, 58);
        };

        $section('Identité et coordonnées');
        $statutAge = !empty($p['mineur'])
            ? 'Mineur au 1er janvier ' . $annee . ' (tarif jeune)'
            : 'Majeur au 1er janvier ' . $annee;
        $ligne('Nom et prénom', $p['first_name'] . ' ' . $p['last_name']);
        $ligne('Sexe', (string) ($p['sexe'] ?? ''));
        $ligne('Nom de naissance', (string) ($p['nom_naissance'] ?? ''));
        $ligne('Année d\'adhésion et de licence', (string) $annee);
        $ligne('Date de naissance', ycr_adhesion_date_fr((string) $p['birthdate']) . ' - ' . $statutAge);
        $ligne('Commune de naissance', (string) ($p['commune_naissance'] ?? ''));
        $ligne('Activité principale', (string) ($p['activite_principale'] ?? 'Dériveur'));
        $ligne('Type de pratique', (string) ($p['type_pratique'] ?? 'Loisir'));
        $ligne('Pratique corporative', (string) ($p['pratique_corporative'] ?? 'non') === 'oui' ? 'Oui' : 'Non');
        $ligne('En situation de handicap', (string) ($p['situation_handicap'] ?? 'non') === 'oui' ? 'Oui' : 'Non');
        $ligne('Utilisation de l\'adresse', (string) ($p['utilisation_adresse'] ?? 'non') === 'oui' ? 'Oui' : 'Non');
        $ligne('Statut licence', ycr_adhesion_libelle_licencie((string) $p['licencie']));
        $numeroLicence = trim((string) ($p['numero_licence'] ?? ''));
        $ligne('N° de licence', $numeroLicence);
        $ligne('Souhaite naviguer', !empty($p['navigue']) ? 'Oui' : 'Non');
        $ligne('Adresse', (string) ($p['adresse'] ?? ''));
        $ligne('Code postal / localité', trim((string) ($p['code_postal'] ?? '') . ' ' . (string) ($p['ville'] ?? '')));
        $ligne('Pays', ycr_adhesion_pays_libelle((string) ($p['pays'] ?? 'FR')));
        $telephones = ycr_adhesion_telephones_participant($p);
        if (!$telephones) {
            $ligne('Téléphone', '');
        } else {
            foreach ($telephones as $libelleTelephone => $valeurTelephone) {
                $ligne($libelleTelephone, $valeurTelephone);
            }
        }
        $ligne('E-mail', (string) ($p['email'] ?? ''));

        $urgenceNomComplet = trim((string) ($p['urgence_prenom'] ?? '') . ' ' . (string) ($p['urgence_nom'] ?? ''));
        $urgenceTel = trim((string) ($p['urgence_tel'] ?? ''));
        $urgenceLien = trim((string) ($p['urgence_lien_familial'] ?? ''));
        if ($urgenceNomComplet !== '' || $urgenceTel !== '' || $urgenceLien !== '') {
            $section('Contact d\'urgence');
            $ligne('Nom et prénom', $urgenceNomComplet);
            $ligne('Téléphone', $urgenceTel);
            $ligne('Lien familial', $urgenceLien);
        }

        if (!empty($p['mineur']) && !empty($p['navigue'])) {
            $section('Responsable légal');
            $ligne('Nom et prénom', trim((string) ($p['responsable_prenom'] ?? '') . ' ' . (string) ($p['responsable_nom'] ?? '')));
            $ligne('Adresse', (string) ($p['responsable_adresse'] ?? ''));
            $ligne('Code postal / localité', trim((string) ($p['responsable_code_postal'] ?? '') . ' ' . (string) ($p['responsable_ville'] ?? '')));
            $ligne('Pays', ycr_adhesion_pays_libelle((string) ($p['responsable_pays'] ?? 'FR')));
            $telephonesResponsable = ycr_adhesion_telephones_responsable($p);
            if (!$telephonesResponsable) {
                $ligne('Téléphone', '');
            } else {
                foreach ($telephonesResponsable as $libelleTelephone => $valeurTelephone) {
                    $ligne($libelleTelephone, $valeurTelephone);
                }
            }
            $ligne('E-mail', (string) ($p['responsable_email'] ?? ''));
            $ligne('Soins d\'urgence', !empty($p['mineur_autorise_soins_urgence']) ? 'Autorisés (transport hospitalier inclus)' : 'Non autorisés');
            if (!empty($p['navigue'])) {
                $ligne('Sortie seul(e)', !empty($p['mineur_autorise_sortie_seul']) ? 'Autorisée' : 'Non autorisée');
            }
        }

        $section('Dossier coureur - sécurité sociale et mutuelle');
        $ligne('Centre de sécurité sociale', (string) ($p['centre_secu'] ?? ''));
        $ligne('Numéro de sécurité sociale', (string) ($p['numero_secu'] ?? ''));
        $mutuelleChamps = ycr_adhesion_mutuelle_champs($p);
        $ligne('Nom de la mutuelle', $mutuelleChamps[0]);
        $ligne('Numéro de contrat', $mutuelleChamps[1]);

        if (!empty($p['mineur'])) {
            $section('Autorisations et attestations régate');
            $ligne('Autorisation navigation', !empty($p['regate_autorise_navigation'])
                ? 'Oui - période du 1er janvier au 31 décembre ' . $annee
                : 'Non');
            $ligne('Intervention médicale', !empty($p['regate_autorise_medical']) ? 'Oui' : 'Non');
            $ligne('Transport', !empty($p['regate_autorise_transport']) ? 'Oui' : 'Non');
            $ligne('Conformité E.P.I', !empty($p['regate_certifie_epi']) ? 'Oui' : 'Non');
        }

        $section('Options et attestations générales');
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
            if (!empty($p['regate'])) {
                $options[] = 'Régate';
            }
            $ligne('Options', $options ? implode(' ; ', $options) : 'Aucune');
            $ligne('Règlement intérieur', !empty($p['accepte_reglement']) ? 'Accepté' : 'Non accepté');
        }
        $ligne('Notice d\'assurance', !empty($p['assurance_notice']) ? 'Attestée' : 'Non attestée');
        if (!empty($p['navigue'])) {
            $ligne('Droit à l\'image', !empty($p['droit_image']) ? 'Oui - autorisation accordée' : 'Non - refus');
        }

        $section('Pièces justificatives');
        $pieces = [];
        foreach ($slotsDocuments as $slot => $metaDocument) {
            $document = ycr_adhesion_document_du_participant($p, $slot);
            if ($document === null) {
                continue;
            }
            $nomOriginal = trim((string) ($document['name'] ?? ''));
            $pieces[] = $metaDocument['label'] . ' : ' . ($nomOriginal !== '' ? $nomOriginal : basename((string) $document['file']))
                . ' (' . (string) $document['file'] . ')';
        }
        $ligne('Documents fournis', $pieces ? implode("\n", $pieces) : 'Aucun');
        $ligne('Signataire', !empty($p['mineur']) ? 'Responsable légal' : 'Participant');
        $ligne('Dossier établi le', date('d/m/Y'));

        if ($pdf->GetY() > 236) {
            $pdf->AddPage();
        }
        $pdf->Ln(2);
        $ySignature = max($pdf->GetY(), 235);
        $pdf->SetXY(15, $ySignature);
        $pdf->SetFont('Helvetica', 'B', 8.5);
        $labelSignature = ycr_adhesion_signature_libelle($p);
        $pdf->Cell(80, 5, ycr_adhesion_pdf_texte($labelSignature), 0, 1);
        $cheminSignature = $orderDir . '/' . (string) ($p['signature_file'] ?? '');
        $yImage = $pdf->GetY() + 1;
        if (!empty($p['signature_file']) && is_file($cheminSignature)) {
            $pdf->Image($cheminSignature, 15, $yImage, 70, 22, 'JPEG');
        }
        $pdf->SetDrawColor(200, 210, 216);
        $pdf->Rect(15, $yImage, 70, 22);
        $pdf->SetXY(95, $yImage + 4);
        $pdf->SetFont('Helvetica', 'I', 8);
        $pdf->MultiCell(95, 4, ycr_adhesion_pdf_texte('Dossier coureur généré automatiquement pour la commande ' . $ref . '. Les pièces originales sont conservées dans l\'espace privé du club.'), 0, 'L');

        $pdf->SetAutoPageBreak(false);
        $pdf->SetXY(15, 284);
        $pdf->SetFont('Helvetica', 'I', 7.5);
        $pdf->SetTextColor(110, 120, 128);
        $pdf->Cell(0, 5, ycr_adhesion_pdf_texte('YCRouen76 - Dossier coureur ' . $annee . ' - ' . $ref . ' - page ' . $pdf->PageNo() . ' / ' . $nb), 0, 0, 'C');
        $pdf->SetAutoPageBreak(true, 14);
    }

    $dossierPdf = dirname($cheminPdf);
    if (!is_dir($dossierPdf) && !@mkdir($dossierPdf, 0700, true) && !is_dir($dossierPdf)) {
        throw new YcrAdhesionErreur('Impossible de générer le dossier coureur PDF.');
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

function ycr_adhesion_encoder_sujet_email(string $sujet): string
{
    $sujet = str_replace(["\r", "\n"], ' ', $sujet);
    return '=?UTF-8?B?' . base64_encode($sujet) . '?=';
}

function ycr_adhesion_construire_mime_email(string $texte, string $html = '', string $cheminPdf = '', string $nomPdf = 'adhesion.pdf', array $piecesJointes = []): array
{
    $nomPdf = preg_replace('/[^A-Za-z0-9._-]/', '-', $nomPdf);
    if ($nomPdf === '' || $nomPdf === '.' || $nomPdf === '..') {
        $nomPdf = 'adhesion.pdf';
    }
    $aJoindre = [];
    if ($cheminPdf !== '' && is_file($cheminPdf)) {
        $aJoindre[] = ['chemin' => $cheminPdf, 'nom' => $nomPdf];
    }
    foreach ($piecesJointes as $piece) {
        if (!is_array($piece)) {
            continue;
        }
        $cheminPiece = (string) ($piece['chemin'] ?? '');
        if ($cheminPiece === '' || !is_file($cheminPiece)) {
            continue;
        }
        $nomPiece = preg_replace('/[^A-Za-z0-9._-]/', '-', (string) ($piece['nom'] ?? basename($cheminPiece)));
        if ($nomPiece === '' || $nomPiece === '.' || $nomPiece === '..') {
            $nomPiece = 'piece-jointe.pdf';
        }
        $aJoindre[] = ['chemin' => $cheminPiece, 'nom' => $nomPiece];
    }
    $boundary = '=_ycr_adhesion_' . bin2hex(random_bytes(8));
    $partTexte = "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($texte), 76, "\r\n");
    $corps = '';

    if ($html !== '') {
        $boundaryAlt = '=_ycr_adhesion_alt_' . bin2hex(random_bytes(8));
        $partHtml = "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($html), 76, "\r\n");
        $corps .= '--' . $boundary . "\r\n"
            . 'Content-Type: multipart/alternative; boundary="' . $boundaryAlt . "\"\r\n\r\n"
            . '--' . $boundaryAlt . "\r\n"
            . $partTexte
            . '--' . $boundaryAlt . "\r\n"
            . $partHtml
            . '--' . $boundaryAlt . "--\r\n";
    } else {
        $corps .= '--' . $boundary . "\r\n" . $partTexte . "\r\n";
    }

    foreach ($aJoindre as $piece) {
        $contenuPdf = (string) file_get_contents($piece['chemin']);
        $corps .= '--' . $boundary . "\r\n"
            . 'Content-Type: application/pdf; name="' . $piece['nom'] . "\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . 'Content-Disposition: attachment; filename="' . $piece['nom'] . "\"\r\n\r\n"
            . chunk_split(base64_encode($contenuPdf), 76, "\r\n") . "\r\n";
    }
    $corps .= '--' . $boundary . "--\r\n";

    return [
        'content_type' => 'multipart/mixed; boundary="' . $boundary . '"',
        'corps' => $corps,
    ];
}

function ycr_adhesion_expedier_email(
    string $destinataire,
    string $sujet,
    string $texte,
    string $replyTo,
    string $cheminPdf,
    string $nomPdf,
    string $messageJournal,
    array $contexteJournal = [],
    string $html = '',
    array $piecesJointes = []
): bool {
    if ($destinataire === '' || !filter_var($destinataire, FILTER_VALIDATE_EMAIL)) {
        ycr_adhesion_log($messageJournal, $contexteJournal + ['motif' => 'destinataire invalide']);
        return false;
    }
    $config = ycr_adhesion_config();
    $from = trim((string) ($config['contact_email'] ?? 'contact@ycr76.fr'));
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $from = 'contact@ycr76.fr';
    }

    $mime = ycr_adhesion_construire_mime_email($texte, trim($html), $cheminPdf, $nomPdf, $piecesJointes);
    $entetes = [
        'MIME-Version: 1.0',
        'From: YCRouen76 <' . $from . '>',
    ];
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $entetes[] = 'Reply-To: ' . $replyTo;
    }
    $entetes[] = 'Content-Type: ' . $mime['content_type'];
    $entetes[] = 'X-Mailer: PHP/' . PHP_VERSION;

    if (!function_exists('mail')) {
        return false;
    }
    $envoye = @mail($destinataire, ycr_adhesion_encoder_sujet_email($sujet), $mime['corps'], implode("\r\n", $entetes));
    if (!$envoye) {
        ycr_adhesion_log($messageJournal, $contexteJournal);
    }
    return (bool) $envoye;
}

function ycr_adhesion_envoyer_email(array $order, string $cheminPdf): bool
{
    $config = ycr_adhesion_config();
    $destinataire = ycr_adhesion_contact_email();
    $payer = $order['payer'];
    $anneesTexte = ycr_adhesion_libelle_annees_order($order);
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

    $aidesTexte = '';
    $aidesPricing = is_array($order['pricing']['aides'] ?? null) ? $order['pricing']['aides'] : [];
    $lignesAidesTexte = [];
    if (!empty($aidesPricing['atouts_normandie']) && is_array($aidesPricing['atouts_normandie'])) {
        $aide = $aidesPricing['atouts_normandie'];
        $lignesAidesTexte[] = '- Atouts Normandie n° ' . (string) ($aide['numero'] ?? '')
            . ' (code ' . (string) ($aide['code'] ?? '') . ') : '
            . ycr_adhesion_eur(-(int) ($aide['montant_cents'] ?? 0));
    }
    if (!empty($aidesPricing['pass_sport']) && is_array($aidesPricing['pass_sport'])) {
        $aide = $aidesPricing['pass_sport'];
        $lignesAidesTexte[] = '- Pass Sport n° ' . (string) ($aide['numero'] ?? '') . ' : '
            . ycr_adhesion_eur(-(int) ($aide['montant_cents'] ?? 0));
    }
    if ($lignesAidesTexte) {
        $aidesTexte = "Aides appliquées :\n" . implode("\n", $lignesAidesTexte) . "\n";
    }

    $lignesTexte = [];
    foreach ($order['participants'] as $i => $p) {
        $emailParticipant = trim((string) ($p['email'] ?? ''));
        $telephonesParticipant = ycr_adhesion_telephones_participant($p);
        $telParticipant = $telephonesParticipant
            ? implode(' / ', array_map(static function ($libelle, $valeur) {
                return $libelle . ' : ' . $valeur;
            }, array_keys($telephonesParticipant), $telephonesParticipant))
            : '';
        $numLicence = trim((string) ($p['numero_licence'] ?? ''));
        $sexeParticipant = trim((string) ($p['sexe'] ?? ''));
        $lignesTexte[] = 'Participant ' . ($i + 1) . ' : ' . $p['first_name'] . ' ' . $p['last_name']
            . ' - sexe : ' . ($sexeParticipant !== '' ? $sexeParticipant : 'non renseigné')
            . ' - année : ' . (int) ($p['annee'] ?? $order['year'] ?? 0)
            . ' - nom de naissance : ' . (trim((string) ($p['nom_naissance'] ?? '')) !== '' ? (string) $p['nom_naissance'] : 'non renseigné')
            . ' - né(e) le ' . ycr_adhesion_date_fr($p['birthdate'])
            . ' - commune de naissance : ' . (trim((string) ($p['commune_naissance'] ?? '')) !== '' ? (string) $p['commune_naissance'] : 'non renseignée')
            . ' - activité principale : ' . (string) ($p['activite_principale'] ?? 'Dériveur')
            . ' - type de pratique : ' . (string) ($p['type_pratique'] ?? 'Loisir')
            . ' - pratique corporative : ' . ((string) ($p['pratique_corporative'] ?? 'non') === 'oui' ? 'oui' : 'non')
            . ' - en situation de handicap : ' . ((string) ($p['situation_handicap'] ?? 'non') === 'oui' ? 'oui' : 'non')
            . ' - utilisation de l\'adresse : ' . ((string) ($p['utilisation_adresse'] ?? 'non') === 'oui' ? 'oui' : 'non')
            . ' - ' . (!empty($p['mineur']) ? 'mineur' : 'majeur')
            . ' - statut licence : ' . ycr_adhesion_libelle_licencie((string) $p['licencie'])
            . ($numLicence !== '' ? ' (n° ' . $numLicence . ')' : '')
            . ' - navigue : ' . (!empty($p['navigue']) ? 'oui' : 'non')
            . ' - régate : ' . (!empty($p['regate']) ? 'oui' : 'non')
            . ' - e-mail : ' . ($emailParticipant !== '' ? $emailParticipant : 'non renseigné')
            . ' - téléphone : ' . ($telParticipant !== '' ? $telParticipant : 'non renseigné');
    }
    $liensDocs = '';
    $slotsDocuments = ycr_adhesion_document_slots();
    foreach ($order['participants'] as $i => $p) {
        foreach ($slotsDocuments as $slot => $metaDocument) {
            $document = ycr_adhesion_document_du_participant($p, $slot);
            if ($document === null) {
                continue;
            }
            $url = ycr_adhesion_doc_url((string) $order['id'], $i, $ttl, $slot);
            $liensDocs .= '- ' . $p['first_name'] . ' ' . $p['last_name'] . ' — ' . $metaDocument['label']
                . ' (' . ($document['name'] ?? 'document') . ') : ' . $url . "\n";
        }
    }

    $piecesJointes = [];
    $mentionDossier = '';
    if (ycr_adhesion_a_dossier_coureur($order)) {
        $cheminDossier = ycr_adhesion_chemin_pdf_dossier_coureur($order);
        if (is_file($cheminDossier)) {
            $piecesJointes[] = [
                'chemin' => $cheminDossier,
                'nom' => 'dossier-coureur-' . preg_replace('/[^A-Za-z0-9._-]/', '-', $ref) . '.pdf',
            ];
            $mentionDossier = "Le PDF dossier coureur (une page par participant à la régate, avec ses informations, autorisations et signature) est également joint.\n\n";
        }
    }

    $introduction = $modePaiement === '3x'
        ? 'Une adhésion en ligne a été validée sur HelloAsso avec un paiement en 3 fois.'
        : 'Une adhésion en ligne a été réglée sur HelloAsso.';
    $texte = "Bonjour,\n\n"
        . $introduction . "\n\n"
        . "Référence : " . $ref . "\n"
        . "Année(s) : " . $anneesTexte . "\n"
        . "Montant total : " . $total . "\n"
        . ($don > 0 ? "Dont don supplémentaire au club : " . ycr_adhesion_eur($don) . "\n" : '')
        . $aidesTexte
        . $detailsPaiement
        . "Payeur : " . $payer['first_name'] . ' ' . $payer['last_name'] . ' <' . $payer['email'] . ">\n"
        . "Commande HelloAsso : " . (string) ($order['helloasso']['order_id'] ?? '-') . "\n"
        . "Paiement HelloAsso : " . (string) ($order['helloasso']['payment_id'] ?? '-') . "\n\n"
        . "Participants :\n" . implode("\n", $lignesTexte) . "\n\n"
        . "Le PDF récapitulatif (une page par participant, avec les signatures) est joint à cet e-mail.\n\n"
        . $mentionDossier
        . "Documents (liens privés valables " . $ttl . " jours) :\n"
        . ($liensDocs !== '' ? $liensDocs : "Aucun document fourni.\n")
        . "\nCordialement,\nLe site du YCRouen76\n";

    $nomPdf = 'adhesion-' . preg_replace('/[^A-Za-z0-9._-]/', '-', $ref) . '.pdf';
    return ycr_adhesion_expedier_email(
        $destinataire,
        'Adhésion YCRouen76 ' . $anneesTexte . ' réglée - ' . $ref,
        $texte,
        (string) $payer['email'],
        $cheminPdf,
        $nomPdf,
        'Envoi e-mail adhésion en échec',
        ['ref' => $ref],
        '',
        $piecesJointes
    );
}

function ycr_adhesion_date_heure_fr(string $iso): string
{
    $iso = trim($iso);
    if ($iso === '') {
        return '';
    }
    try {
        $date = new DateTimeImmutable($iso);
        return $date->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y H:i');
    } catch (Throwable $e) {
        return $iso;
    }
}

function ycr_adhesion_scenario_email_acheteur(array $order): string
{
    foreach (($order['pricing']['lignes'] ?? []) as $ligne) {
        $type = is_array($ligne) ? (string) ($ligne['type'] ?? '') : '';
        if ($type === 'cotisation' || $type === 'cotisation_familiale') {
            return 'avec_cotisation';
        }
    }
    return 'licence_seule';
}

function ycr_adhesion_charger_modele_email_acheteur(string $scenario): ?array
{
    $fichiers = [
        'licence_seule' => 'adhesion-licence-seule.php',
        'avec_cotisation' => 'adhesion-avec-cotisation.php',
    ];
    if (!isset($fichiers[$scenario])) {
        return null;
    }
    $chemin = __DIR__ . '/emails/' . $fichiers[$scenario];
    if (!is_file($chemin)) {
        return null;
    }
    if (!defined('YCR_ADHESION_EMAIL_TEMPLATE')) {
        define('YCR_ADHESION_EMAIL_TEMPLATE', true);
    }
    $modele = include $chemin;
    if (!is_array($modele)) {
        return null;
    }
    $sujet = trim((string) ($modele['subject'] ?? ''));
    $corps = (string) ($modele['body'] ?? '');
    if ($sujet === '' || trim($corps) === '') {
        return null;
    }
    return ['subject' => $sujet, 'body' => $corps, 'html' => (string) ($modele['html'] ?? '')];
}

function ycr_adhesion_placeholders_email_acheteur(array $order): array
{
    $payer = is_array($order['payer'] ?? null) ? $order['payer'] : [];
    $pricing = is_array($order['pricing'] ?? null) ? $order['pricing'] : [];
    $prenomPayeur = trim((string) ($payer['first_name'] ?? ''));
    $nomPayeur = trim((string) ($payer['last_name'] ?? ''));
    $total = ycr_adhesion_eur((int) ($pricing['total_cents'] ?? 0));
    $don = (int) ($pricing['don_cents'] ?? 0);
    $planPaiement = ycr_adhesion_plan_commande($order);
    $modePaiement = (string) ($planPaiement['mode'] ?? 'full');

    if ($modePaiement === '3x') {
        $lignesPaiement = [
            'Paiement en 3 fois (premier règlement encaissé, prochaines échéances programmées) :',
            '- 1er règlement le ' . ycr_adhesion_date_fr((string) ($planPaiement['initial_date'] ?? ''))
                . ' : ' . ycr_adhesion_eur((int) ($planPaiement['initial_cents'] ?? 0)),
        ];
        foreach (($planPaiement['terms'] ?? []) as $echeance) {
            $lignesPaiement[] = '- prélèvement prévu le ' . ycr_adhesion_date_fr((string) ($echeance['date'] ?? ''))
                . ' : ' . ycr_adhesion_eur((int) ($echeance['amount_cents'] ?? 0));
        }
        $detailsPaiement = implode("\n", $lignesPaiement);
        $modePaiementTexte = 'en 3 fois';
    } else {
        $detailsPaiement = 'Paiement comptant : ' . $total;
        $modePaiementTexte = 'comptant';
    }

    $lignes = [];
    foreach (($pricing['lignes'] ?? []) as $ligne) {
        if (!is_array($ligne)) {
            continue;
        }
        $libelle = trim((string) ($ligne['libelle'] ?? ''));
        $lignes[] = '- ' . ($libelle !== '' ? $libelle : 'Ligne de commande')
            . ' : ' . ycr_adhesion_eur((int) ($ligne['montant_cents'] ?? 0));
    }

    $participants = [];
    foreach (($order['participants'] ?? []) as $i => $participant) {
        if (!is_array($participant)) {
            continue;
        }
        $nom = trim((string) ($participant['first_name'] ?? '') . ' ' . (string) ($participant['last_name'] ?? ''));
        $infos = ['- ' . ((int) $i + 1) . '. ' . ($nom !== '' ? $nom : 'Participant')];
        $sexeParticipant = trim((string) ($participant['sexe'] ?? ''));
        if ($sexeParticipant !== '') {
            $infos[] = 'sexe : ' . $sexeParticipant;
        }
        if (!empty($participant['nom_naissance'])) {
            $infos[] = 'nom de naissance : ' . (string) $participant['nom_naissance'];
        }
        if (!empty($participant['birthdate'])) {
            $infos[] = 'né(e) le ' . ycr_adhesion_date_fr((string) $participant['birthdate']);
        }
        if (!empty($participant['commune_naissance'])) {
            $infos[] = 'commune de naissance : ' . (string) $participant['commune_naissance'];
        }
        $infos[] = 'activité principale : ' . (string) ($participant['activite_principale'] ?? 'Dériveur');
        $infos[] = 'type de pratique : ' . (string) ($participant['type_pratique'] ?? 'Loisir');
        $infos[] = 'pratique corporative : ' . ((string) ($participant['pratique_corporative'] ?? 'non') === 'oui' ? 'oui' : 'non');
        $infos[] = 'en situation de handicap : ' . ((string) ($participant['situation_handicap'] ?? 'non') === 'oui' ? 'oui' : 'non');
        $infos[] = 'utilisation de l\'adresse : ' . ((string) ($participant['utilisation_adresse'] ?? 'non') === 'oui' ? 'oui' : 'non');
        $infos[] = 'année : ' . (int) ($participant['annee'] ?? $order['year'] ?? 0);
        $infos[] = 'licence : ' . ycr_adhesion_libelle_licencie((string) ($participant['licencie'] ?? ''));
        $infos[] = 'navigue : ' . (!empty($participant['navigue']) ? 'oui' : 'non');
        $participants[] = implode(' - ', $infos);
    }

    $datePaiement = ycr_adhesion_date_heure_fr((string) ($order['paid_at'] ?? ''));

    return [
        '{{prenom_payeur}}' => $prenomPayeur,
        '{{nom_payeur}}' => $nomPayeur,
        '{{nom_complet_payeur}}' => trim($prenomPayeur . ' ' . $nomPayeur),
        '{{email_payeur}}' => trim((string) ($payer['email'] ?? '')),
        '{{reference}}' => (string) ($order['ref'] ?? ''),
        '{{annee}}' => ycr_adhesion_libelle_annees_order($order),
        '{{date_paiement}}' => $datePaiement,
        '{{montant_total}}' => $total,
        '{{montant_don}}' => ycr_adhesion_eur($don),
        '{{ligne_don}}' => $don > 0 ? 'Dont don supplémentaire au club : ' . ycr_adhesion_eur($don) . "\n" : '',
        '{{mode_paiement}}' => $modePaiementTexte,
        '{{details_paiement}}' => $detailsPaiement,
        '{{lignes_commande}}' => $lignes ? implode("\n", $lignes) : '- Aucune ligne de commande',
        '{{participants}}' => $participants ? implode("\n", $participants) : '- Aucun participant',
        '{{nombre_participants}}' => (string) count($participants),
        '{{commande_helloasso}}' => (string) ($order['helloasso']['order_id'] ?? '-'),
        '{{paiement_helloasso}}' => (string) ($order['helloasso']['payment_id'] ?? '-'),
        '{{email_club}}' => ycr_adhesion_contact_email(),
        '{{url_site}}' => ycr_adhesion_site_url(),
    ];
}

function ycr_adhesion_echapper_html(string $texte): string
{
    return htmlspecialchars($texte, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ycr_adhesion_placeholders_html_email_acheteur(array $placeholders): array
{
    $html = [];
    foreach ($placeholders as $cle => $valeur) {
        $html[$cle] = nl2br(ycr_adhesion_echapper_html((string) $valeur), false);
    }
    return $html;
}

function ycr_adhesion_construire_email_acheteur(array $order): ?array
{
    $destinataire = trim((string) ($order['payer']['email'] ?? ''));
    if ($destinataire === '' || !filter_var($destinataire, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    $scenario = ycr_adhesion_scenario_email_acheteur($order);
    $modele = ycr_adhesion_charger_modele_email_acheteur($scenario);
    if ($modele === null) {
        return null;
    }
    $placeholders = ycr_adhesion_placeholders_email_acheteur($order);
    $sujet = trim(strtr($modele['subject'], $placeholders));
    $texte = strtr($modele['body'], $placeholders);
    $html = '';
    if (trim($modele['html']) !== '') {
        $html = trim(strtr($modele['html'], ycr_adhesion_placeholders_html_email_acheteur($placeholders)));
    }
    if ($sujet === '' || trim($texte) === '') {
        return null;
    }
    return [
        'scenario' => $scenario,
        'destinataire' => $destinataire,
        'sujet' => $sujet,
        'texte' => $texte,
        'html' => $html,
    ];
}

function ycr_adhesion_envoyer_email_acheteur(array $order): bool
{
    $ref = (string) ($order['ref'] ?? '');
    $email = ycr_adhesion_construire_email_acheteur($order);
    if ($email === null) {
        ycr_adhesion_log('Préparation e-mail acheteur adhésion en échec', ['ref' => $ref]);
        return false;
    }
    return ycr_adhesion_expedier_email(
        $email['destinataire'],
        $email['sujet'],
        $email['texte'],
        ycr_adhesion_contact_email(),
        '',
        '',
        'Envoi e-mail acheteur adhésion en échec',
        ['ref' => $ref, 'scenario' => $email['scenario']],
        $email['html']
    );
}

/**
 * Vérifie le paiement HelloAsso puis génère le PDF et envoie les e-mails (idempotent).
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

        if (ycr_adhesion_a_dossier_coureur($order)) {
            $cheminDossier = ycr_adhesion_chemin_pdf_dossier_coureur($order);
            if (!is_file($cheminDossier)) {
                ycr_adhesion_generer_pdf_dossier_coureur($order, $cheminDossier);
                $order['dossier_coureur_pdf_file'] = basename($cheminDossier);
                ycr_adhesion_order_sauver($order);
            }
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

        if (empty($order['buyer_email_sent_at'])) {
            if (ycr_adhesion_envoyer_email_acheteur($order)) {
                $order['buyer_email_sent_at'] = date('c');
                unset($order['buyer_email_error']);
            } else {
                $order['buyer_email_error'] = 'Envoi e-mail acheteur en échec le ' . date('c');
                ycr_adhesion_log('E-mail acheteur adhésion non envoyé', ['ref' => $order['ref']]);
            }
            ycr_adhesion_order_sauver($order);
        }
    } finally {
        flock($verrou, LOCK_UN);
        fclose($verrou);
    }

    $clubSent = !empty($order['email_sent_at']);
    $buyerSent = !empty($order['buyer_email_sent_at']);
    return [
        'paye' => true,
        'email_sent' => $clubSent && $buyerSent,
        'club_email_sent' => $clubSent,
        'buyer_email_sent' => $buyerSent,
        'order' => $order,
    ];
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
