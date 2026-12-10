# -*- coding: utf-8 -*-
"""Importe l'onglet Tarifs du classeur vers data/tarifs.yaml et
data/tarifs_centre_loisirs.yaml.

Usage :
    python -X utf8 tools/import_tarifs.py [classeur.xlsx] [--out data/tarifs.yaml]
                                         [--sejours-out data/tarifs_centre_loisirs.yaml]
                                         [--write]

Sans fichier en argument, le classeur publié est téléchargé automatiquement
depuis Google Sheets : toute ligne ajoutée dans l'onglet « Tarifs » est donc
prise en compte sans étape manuelle. Un fichier local peut aussi être fourni.

La feuille doit contenir « Montant » et au moins « Slug » ou « Objet ».
Quand « Slug » est present, il est utilise tel quel ; sinon il est genere depuis « Objet ».
Les autres colonnes (ex. « À traiter ») sont ignorees.

La grille des séjours (page « tarifs centre de loisirs ») est calculée à partir
des lignes « base-sejour-* », « semaine-* » et « pct-sejour-* » :
prix = base x pourcentage de la semaine x pourcentage de la colonne.
Les colonnes et les catégories de semaines sont découvertes automatiquement :
ajouter une ligne « pct-sejour-... » ajoute une colonne, ajouter une ligne
« semaine-... » ajoute une catégorie (son pourcentage vient de « pct-semaine-... »
s'il existe, sinon des valeurs connues haute/moyenne/basse).
Sans --write, le YAML est affiche sans ecrire les fichiers.
"""
from __future__ import annotations

import argparse
import ast
import operator
import re
import sys
import tempfile
import time
import urllib.request
from datetime import date
from decimal import ROUND_HALF_UP, Decimal
from pathlib import Path

import yaml
from openpyxl import load_workbook
from openpyxl.utils import get_column_letter

SITE = Path(__file__).resolve().parents[1]
DEFAULT_URL = (
    "https://docs.google.com/spreadsheets/d/e/"
    "2PACX-1vQH1aDY8iQ9UVSqe3RblNTxDIYnixm5DnjEsAPwv76PfVC48kyOYTkXrLJbgQiUHxRpVN0UKoLETkw6"
    "/pub?output=xlsx"
)
DEFAULT_OUT = SITE / "data" / "tarifs.yaml"
DEFAULT_SEJOURS_OUT = SITE / "data" / "tarifs_centre_loisirs.yaml"
sys.path.insert(0, str(Path(__file__).resolve().parent))

from import_xlsx import slugify

COLONNES = ("Montant",)

# Tarifs calculés de la page « centre de loisirs » : ces lignes ne sont pas des
# montants simples, elles servent à construire la grille des séjours.
# Toute ligne dont le slug commence par un de ces préfixes est exclue de
# data/tarifs.yaml et prise en compte dans la grille.
SEJOUR_PREFIXES = ("base-sejour-", "semaine-", "pct-sejour-", "pct-semaine-")
SEJOUR_APPLICATION = "application-tarif"
SEJOUR_BASE_SLUG = "base-sejour-bp-1-20"
SEMAINE_PCT = {"haute": 100.0, "moyenne": 91.0, "basse": 81.0}
# Libellés connus des colonnes ; les autres colonnes sont nommées d'après leur slug.
LIBELLES_SEJOUR = {
    "bp-1-20": "Base principale (1 à 20)",
    "bp-20-40": "Base principale (21 à 40)",
    "st-georges-1-20": "Base Saint-Georges (1 à 20)",
    "sud-1-10": "Base Sud (1 à 10)",
    "sud-11-12": "Base Sud (11 à 20)",
}
MOIS = (
    "",
    "janvier",
    "février",
    "mars",
    "avril",
    "mai",
    "juin",
    "juillet",
    "août",
    "septembre",
    "octobre",
    "novembre",
    "décembre",
)


def montant_nombre(valeur: object) -> float:
    if isinstance(valeur, (int, float)):
        return float(valeur)
    texte = str(valeur).strip().replace("\u00a0", " ").replace("€", "").strip()
    texte = texte.replace(" ", "")
    if "," in texte and "." in texte:
        texte = (
            texte.replace(",", "")
            if texte.rfind(".") > texte.rfind(",")
            else texte.replace(".", "").replace(",", ".")
        )
    elif "," in texte:
        texte = texte.replace(",", ".")
    return float(texte)


def montant_affichage(valeur: float) -> str:
    if abs(valeur - round(valeur)) < 1e-9:
        nombre = str(int(round(valeur)))
    else:
        entier, decimal = f"{valeur:.2f}".split(".")
        nombre = f"{entier},{decimal}"
    nombre = re.sub(r"\B(?=(\d{3})+(?!\d))", " ", nombre.split(",")[0]) + (
        "," + nombre.split(",")[1] if "," in nombre else ""
    )
    return f"{nombre} €"


def humaniser_slug(slug: str) -> str:
    return slug.replace("-", " ").capitalize()


def est_tarif_sejour(slug: str) -> bool:
    return slug == SEJOUR_APPLICATION or slug.startswith(SEJOUR_PREFIXES)


def libelle_colonne(cle: str) -> str:
    if cle in LIBELLES_SEJOUR:
        return LIBELLES_SEJOUR[cle]
    mots = cle.split("-")
    if len(mots) >= 3 and mots[-1].isdigit() and mots[-2].isdigit():
        return f"{' '.join(mots[:-2]).capitalize()} ({mots[-2]} à {mots[-1]})"
    return cle.replace("-", " ").capitalize()


def arrondi_euro(valeur: float) -> int:
    return int(Decimal(str(valeur)).quantize(Decimal("1"), rounding=ROUND_HALF_UP))


def liste_semaines(valeur: object) -> list[int]:
    """Lit « 27, 28, 29 » ou « 31-34 » et renvoie les numéros de semaine."""
    semaines: list[int] = []
    for morceau in re.split(r"[,;\s]+", str(valeur or "").strip()):
        if not morceau:
            continue
        plage = re.fullmatch(r"(\d+)\s*[-–]\s*(\d+)", morceau)
        if plage:
            debut, fin = int(plage.group(1)), int(plage.group(2))
            semaines.extend(range(debut, fin + 1))
        else:
            semaines.append(int(morceau))
    return semaines


def libelle_dates(debut: date, fin: date) -> str:
    if debut.month == fin.month:
        return f"{debut.day} au {fin.day} {MOIS[fin.month]}"
    return f"{debut.day} {MOIS[debut.month]} au {fin.day} {MOIS[fin.month]}"


def construire_sejours(speciaux: dict[str, object]) -> dict[str, object] | None:
    if not speciaux:
        return None

    if SEJOUR_APPLICATION not in speciaux:
        raise SystemExit(
            f"Tarif centre de loisirs incomplet : ligne '{SEJOUR_APPLICATION}' absente"
        )
    if SEJOUR_BASE_SLUG not in speciaux:
        raise SystemExit(
            f"Tarif centre de loisirs incomplet : ligne '{SEJOUR_BASE_SLUG}' absente"
        )

    annee = int(round(montant_nombre(speciaux[SEJOUR_APPLICATION])))
    base_cle = SEJOUR_BASE_SLUG[len("base-sejour-"):]
    base = montant_nombre(speciaux[SEJOUR_BASE_SLUG])

    colonnes = [
        {
            "cle": base_cle,
            "libelle": libelle_colonne(base_cle),
            "pct": 100,
            "ref": SEJOUR_BASE_SLUG,
        }
    ]
    for slug in speciaux:
        if not slug.startswith("pct-sejour-"):
            continue
        cle = slug[len("pct-sejour-"):] or slug
        colonnes.append(
            {
                "cle": cle,
                "libelle": libelle_colonne(cle),
                "pct": int(round(montant_nombre(speciaux[slug]))),
                "ref": slug,
            }
        )
    if len(colonnes) < 2:
        raise SystemExit(
            "Tarif centre de loisirs incomplet : aucune ligne 'pct-sejour-*'"
        )

    semaines_slugs = [slug for slug in speciaux if slug.startswith("semaine-")]
    if not semaines_slugs:
        raise SystemExit(
            "Tarif centre de loisirs incomplet : aucune ligne 'semaine-*'"
        )

    def pct_categorie(categorie: str) -> float:
        if categorie in SEMAINE_PCT:
            return SEMAINE_PCT[categorie]
        pct_slug = f"pct-semaine-{categorie}"
        if pct_slug in speciaux:
            return montant_nombre(speciaux[pct_slug])
        raise SystemExit(
            f"Catégorie de semaine '{categorie}' sans pourcentage : "
            f"ajouter une ligne '{pct_slug}' au classeur"
        )

    categorie_semaine: dict[int, str] = {}
    for slug in semaines_slugs:
        categorie = slug[len("semaine-"):]
        pct_categorie(categorie)
        for numero in liste_semaines(speciaux[slug]):
            if numero in categorie_semaine:
                raise SystemExit(f"Semaine {numero} présente dans plusieurs catégories")
            categorie_semaine[numero] = categorie

    semaines = []
    for numero in sorted(categorie_semaine):
        categorie = categorie_semaine[numero]
        pct_semaine = pct_categorie(categorie)
        debut = date.fromisocalendar(annee, numero, 1)
        fin = date.fromisocalendar(annee, numero, 5)
        montants = {}
        for colonne in colonnes:
            valeur = base * pct_semaine / 100.0 * colonne["pct"] / 100.0
            montant = arrondi_euro(valeur)
            montants[colonne["cle"]] = {
                "montant": montant,
                "affichage": montant_affichage(montant),
            }
        semaines.append(
            {
                "numero": numero,
                "dates": libelle_dates(debut, fin),
                "categorie": categorie,
                "pct": int(round(pct_semaine)),
                "montants": montants,
            }
        )

    return {
        "annee": annee,
        "base": int(base) if abs(base - round(base)) < 1e-9 else base,
        "colonnes": colonnes,
        "semaines": semaines,
    }


OPS = {
    ast.Add: operator.add,
    ast.Sub: operator.sub,
    ast.Mult: operator.mul,
    ast.Div: operator.truediv,
}


def valeur_cellule(feuille_valeurs, feuille_formules, coordonnee: str, pile: frozenset[str] = frozenset()) -> float:
    if coordonnee in pile:
        raise ValueError(f"formule circulaire sur {coordonnee}")
    brut = feuille_valeurs[coordonnee].value
    if brut not in (None, ""):
        return montant_nombre(brut)
    formule = feuille_formules[coordonnee].value
    if not (isinstance(formule, str) and formule.startswith("=")):
        raise ValueError(f"cellule {coordonnee} vide")
    expression = formule[1:].replace(",", ".")
    expression = re.sub(
        r"\b[A-Z]{1,3}\d+\b",
        lambda m: repr(valeur_cellule(feuille_valeurs, feuille_formules, m.group(0), pile | {coordonnee})),
        expression,
    )
    noeud = ast.parse(expression, mode="eval").body

    def calculer(n):
        if isinstance(n, ast.Constant) and isinstance(n.value, (int, float)):
            return n.value
        if isinstance(n, ast.BinOp) and type(n.op) in OPS:
            return OPS[type(n.op)](calculer(n.left), calculer(n.right))
        if isinstance(n, ast.UnaryOp) and isinstance(n.op, (ast.UAdd, ast.USub)):
            resultat = calculer(n.operand)
            return resultat if isinstance(n.op, ast.UAdd) else -resultat
        raise ValueError(f"formule non prise en charge : {formule}")

    return calculer(noeud)


def lire_tarifs(xlsx: Path) -> dict[str, dict[str, object]]:
    wb = load_workbook(xlsx, read_only=True, data_only=True)
    wb_formules = load_workbook(xlsx, read_only=True, data_only=False)
    if "Tarifs" not in wb.sheetnames:
        raise SystemExit("Feuille 'Tarifs' absente du classeur")

    feuille = wb["Tarifs"]
    feuille_formules = wb_formules["Tarifs"]
    entetes = [str(c.value or "").strip() for c in feuille[1]]
    for colonne in COLONNES:
        if colonne not in entetes:
            raise SystemExit(f"Colonne '{colonne}' absente de la feuille Tarifs")
    position_slug = entetes.index("Slug") if "Slug" in entetes else None
    position_objet = entetes.index("Objet") if "Objet" in entetes else None
    if position_slug is None and position_objet is None:
        raise SystemExit("La feuille Tarifs doit contenir 'Slug' ou 'Objet'")

    positions = {nom: entetes.index(nom) for nom in COLONNES}
    resultats: dict[str, dict[str, object]] = {}
    speciaux: dict[str, object] = {}
    objets: set[str] = set()

    for numero, ligne in enumerate(feuille.iter_rows(min_row=2, values_only=True), start=2):
        brut_objet = ""
        if position_objet is not None and position_objet < len(ligne):
            brut_objet = str(ligne[position_objet] or "").strip()
        brut_slug = ""
        if position_slug is not None and position_slug < len(ligne):
            brut_slug = str(ligne[position_slug] or "").strip()
        if not brut_objet and not brut_slug:
            continue
        objet = re.sub(r"\s+", " ", brut_objet) if brut_objet else humaniser_slug(brut_slug)
        slug = slugify(brut_slug or objet, maxlen=80)
        if not slug:
            raise SystemExit(f"Ligne {numero} : slug vide pour '{objet}'")
        brut = ligne[positions["Montant"]] if positions["Montant"] < len(ligne) else None

        if est_tarif_sejour(slug):
            speciaux[slug] = brut
            continue

        try:
            if brut in (None, ""):
                coordonnee = f"{get_column_letter(positions['Montant'] + 1)}{numero}"
                nombre = valeur_cellule(feuille, feuille_formules, coordonnee)
            else:
                nombre = montant_nombre(brut)
        except (ValueError, SyntaxError) as exc:
            raise SystemExit(f"Ligne {numero} : montant illisible {brut!r} ({exc})")

        if slug in resultats:
            raise SystemExit(f"Slug duplicate '{slug}' : '{objet}' et '{resultats[slug]['objet']}'")
        if objet in objets:
            raise SystemExit(f"Objet duplicate '{objet}'")
        objets.add(objet)
        resultats[slug] = {
            "objet": objet,
            "montant": int(nombre) if abs(nombre - round(nombre)) < 1e-9 else nombre,
            "affichage": montant_affichage(nombre),
        }

    if not resultats:
        raise SystemExit("Aucun tarif trouve dans la feuille Tarifs")
    if "adhesion-individuelle" in resultats and "adhesion-individuelle-groupe" not in resultats:
        resultats["adhesion-individuelle-groupe"] = dict(
            resultats["adhesion-individuelle"], objet="Adhésion groupe"
        )
    if "stage-voile-internat" not in resultats:
        resultats["stage-voile-internat"] = {
            "objet": "Stage voile internat",
            "montant": 350,
            "affichage": "350 €",
        }
    return resultats, speciaux


def cles_yaml(path: Path) -> set[str]:
    if not path.exists():
        return set()
    try:
        contenu = yaml.safe_load(path.read_text(encoding="utf-8")) or {}
    except (OSError, yaml.YAMLError):
        return set()
    return set(contenu) if isinstance(contenu, dict) else set()


def telecharger_classeur(url: str, destination: Path) -> Path:
    separateur = "&" if "?" in url else "?"
    url = f"{url}{separateur}t={int(time.time())}"
    requete = urllib.request.Request(url, headers={"Cache-Control": "no-cache"})
    with urllib.request.urlopen(requete, timeout=60) as reponse:
        destination.write_bytes(reponse.read())
    return destination


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "xlsx",
        nargs="?",
        help="classeur local ; téléchargé depuis Google Sheets si absent",
    )
    parser.add_argument("--url", default=DEFAULT_URL)
    parser.add_argument("--out", default=str(DEFAULT_OUT))
    parser.add_argument("--sejours-out", default=str(DEFAULT_SEJOURS_OUT))
    parser.add_argument("--write", action="store_true")
    args = parser.parse_args()

    if args.xlsx:
        classeur = Path(args.xlsx)
    else:
        classeur = Path(tempfile.gettempdir()) / "tarifs-google-sheets.xlsx"
        print(f"Téléchargement du classeur : {args.url}")
        try:
            telecharger_classeur(args.url, classeur)
        except OSError as exc:
            raise SystemExit(f"Téléchargement impossible ({args.url}) : {exc}")

    tarifs, speciaux = lire_tarifs(classeur)
    contenu = yaml.safe_dump(tarifs, allow_unicode=True, sort_keys=False)
    sejours = construire_sejours(speciaux)
    contenu_sejours = (
        yaml.safe_dump(sejours, allow_unicode=True, sort_keys=False) if sejours else ""
    )
    sortie = Path(args.out)
    supprimees = sorted(cles_yaml(sortie) - set(tarifs))

    if args.write:
        sortie.parent.mkdir(parents=True, exist_ok=True)
        sortie.write_text(contenu, encoding="utf-8")
        print(f"{len(tarifs)} tarif(s) ecrit(s) dans {sortie}")
        if sejours:
            sortie_sejours = Path(args.sejours_out)
            sortie_sejours.parent.mkdir(parents=True, exist_ok=True)
            sortie_sejours.write_text(contenu_sejours, encoding="utf-8")
            print(
                f"{len(sejours['semaines'])} semaine(s) de séjour "
                f"écrite(s) dans {sortie_sejours}"
            )
        else:
            print(
                "Tarifs centre de loisirs absents du classeur : "
                f"{DEFAULT_SEJOURS_OUT} inchangé."
            )
        if supprimees:
            print("Tarifs retirés du classeur (vérifier les pages qui les citent) :")
            for slug in supprimees:
                print(f"  - {slug}")
    else:
        print(contenu, end="")
        if sejours:
            print("\n# --- tarifs_centre_loisirs.yaml ---\n")
            print(contenu_sejours, end="")
        if supprimees:
            print("\n# Tarifs retirés du classeur : " + ", ".join(supprimees))


if __name__ == "__main__":
    main()
