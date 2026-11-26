# -*- coding: utf-8 -*-
"""Importe le classeur du planning vers content/evenement en mode upsert et supprime les fiches obsolètes.

Usage :
  python -X utf8 tools/import_xlsx.py [classeur.xlsx] [--write]

L'identité d'un événement est (startDate + titre normalisé). Les colonnes
techniques « Réf. site » / « Réf. série » sont ignorées si elles existent
encore, ce qui permet de les retirer du classeur sans créer de doublons.
Les champs non présents dans le classeur (ex. aliases) sont conservés.
"""
import argparse
import json
import re
import unicodedata
from datetime import date, datetime
from pathlib import Path

from openpyxl import load_workbook

SITE = Path(__file__).resolve().parents[1]
CONTENT = SITE / 'content' / 'evenement'
STAGES_CONTENT = SITE / 'content' / 'stages'
DEFAULT_XLSX = SITE.parent / 'planning-evenements.xlsx'
ALIASES_FILE = SITE / 'data' / 'evenements-alias.json'
SURVEYS_FILE = SITE / 'data' / 'sondages.json'

SHEETS = {
    'Régates': 'Régate',
    'Stages': 'Stage',
    'Animations': 'Animation',
}
SURVEY_SHEET = 'Sondages'
SEANCE_SHEET = 'Séances'
TECHNICAL_KEYS = ('Réf. site', 'Réf. série')


def as_date(value):
    if isinstance(value, datetime):
        return value.date()
    if isinstance(value, date):
        return value
    if value in (None, ''):
        return None
    s = str(value).strip()
    for fmt in ('%d/%m/%Y', '%Y-%m-%d', '%d/%m/%y'):
        try:
            return datetime.strptime(s, fmt).date()
        except ValueError:
            pass
    raise ValueError(f'date illisible : {value!r}')


def slugify(text, maxlen=60):
    text = unicodedata.normalize('NFKD', str(text))
    text = ''.join(c for c in text if not unicodedata.combining(c))
    text = text.lower().replace("'", '').replace('’', '')
    text = re.sub(r'[^a-z0-9]+', '-', text).strip('-')
    return text[:maxlen].strip('-')


def norm_title(value):
    text = unicodedata.normalize('NFKD', str(value))
    text = ''.join(c for c in text if not unicodedata.combining(c)).lower()
    text = re.sub(r'\([^)]*\)', '', text)
    text = text.replace("'", '').replace('’', '')
    text = re.sub(r'[^a-z0-9]+', '-', text).strip('-')
    return text


def classes(value):
    if value in (None, ''):
        return []
    return [c.strip() for c in str(value).split(',') if c.strip()]


def text(value):
    if value is None:
        return ''
    return str(value).strip()


def description_md(value):
    brut = text(value).replace('\r\n', '\n').replace('\r', '\n')
    lignes = [ligne.strip() for ligne in brut.split('\n')]
    return '\n\n'.join(ligne for ligne in lignes if ligne)


def build_surveys(wb):
    if SURVEY_SHEET not in wb.sheetnames:
        return None

    ws = wb[SURVEY_SHEET]
    head = [c.value for c in ws[1]]
    surveys = []
    invalid = 0
    for i, raw in enumerate(ws.iter_rows(min_row=2, values_only=True), start=2):
        if all(v in (None, '') for v in raw):
            continue
        row = dict(zip(head, raw))
        title = text(row.get('Titre'))
        url = text(row.get('URL'))
        if not title or not url:
            continue
        try:
            deadline = as_date(row.get('Date fin'))
        except ValueError as exc:
            print(f'  Sondage L{i} ignoree : {exc}')
            invalid += 1
            continue
        surveys.append({
            'titre': title,
            'url': url,
            'dateFin': deadline.isoformat() if deadline else None,
        })

    surveys.sort(key=lambda s: (s['dateFin'] is None, s['dateFin'] or ''))
    return surveys, invalid


def stage_title_counts(wb):
    if 'Stages' not in wb.sheetnames:
        return {}
    ws = wb['Stages']
    head = [c.value for c in ws[1]]
    counts = {}
    for raw in ws.iter_rows(min_row=2, values_only=True):
        if all(v in (None, '') for v in raw):
            continue
        row = dict(zip(head, raw))
        title = norm_title(text(row.get('Titre')))
        if title:
            counts[title] = counts.get(title, 0) + 1
    return counts


def reserved_stage_slugs():
    return {
        path.stem
        for path in STAGES_CONTENT.glob('*.md')
        if path.name != '_index.md'
    }


def render_value(value):
    if isinstance(value, bool):
        return 'true' if value else 'false'
    if isinstance(value, date):
        return value.isoformat()
    return json.dumps(str(value), ensure_ascii=False)


def render_lines(key, value):
    if isinstance(value, list):
        return [f'{key}:'] + [f'  - {json.dumps(str(v), ensure_ascii=False)}' for v in value]
    return [f'{key}: {render_value(value)}']


def front_matter(values):
    lines = ['---']
    for key, value in values:
        if value is None or value == '' or value == []:
            continue
        lines.extend(render_lines(key, value))
    lines.append('---')
    return '\n'.join(lines) + '\n'


def split_doc(content):
    lines = content.splitlines(keepends=True)
    if not lines or lines[0].strip() != '---':
        return [], '', content
    end = None
    for i, line in enumerate(lines[1:], start=1):
        if line.strip() == '---':
            end = i
            break
    if end is None:
        return [], '', content
    return lines[1:end], ''.join(lines[end + 1:]), lines[end]


def parse_fm(lines):
    order = []
    data = {}
    i = 0
    while i < len(lines):
        line = lines[i].rstrip('\n')
        match = re.match(r'^([A-Za-z0-9_-]+):\s*(.*)$', line)
        if not match:
            i += 1
            continue
        key, value = match.group(1), match.group(2).strip()
        if value == '':
            block = []
            i += 1
            while i < len(lines):
                sub = lines[i].rstrip('\n')
                if sub.startswith((' ', '\t')) or sub.strip() == '':
                    block.append(sub)
                    i += 1
                else:
                    break
            data[key] = ('block', block)
        else:
            data[key] = ('scalar', value)
            i += 1
        order.append(key)
    return order, data


def update_doc(path, values, body):
    fm_lines, old_body, delimiter = split_doc(path.read_text(encoding='utf-8'))
    order, data = parse_fm(fm_lines)
    keys = [key for key, _ in values]
    fresh = {key: value for key, value in values if value not in (None, '', [])}
    out = []
    for key in order:
        if key in keys:
            if key in fresh:
                out.extend(render_lines(key, fresh[key]))
            continue
        kind, payload = data[key]
        if kind == 'block':
            out.append(f'{key}:')
            out.extend(payload)
        else:
            out.append(f'{key}: {payload}')
    for key in keys:
        if key not in order and key in fresh:
            out.extend(render_lines(key, fresh[key]))
    new_body = f'\n{body}\n' if body else old_body
    return '---\n' + '\n'.join(out) + '\n' + delimiter.lstrip('\n') + new_body


def find_seance_file(index, titre, dates):
    candidats = index.get(norm_title(titre), [])
    if not candidats:
        return None
    if len(candidats) == 1:
        return candidats[0]
    premiere = dates[0].isoformat() if dates else ''
    for chemin in candidats:
        fm_lines, _, _ = split_doc(chemin.read_text(encoding='utf-8'))
        _, data = parse_fm(fm_lines)
        if data.get('startDate', ('scalar', ''))[1] == premiere:
            return chemin
    for chemin in candidats:
        if chemin.name.startswith('serie-'):
            return chemin
    return candidats[0]


def build_seances(wb, index):
    if SEANCE_SHEET not in wb.sheetnames:
        print(f'\nonglet absent : {SEANCE_SHEET} (séances non modifiées)')
        return [], 0

    ws = wb[SEANCE_SHEET]
    head = [c.value for c in ws[1]]
    groupes = {}
    invalides = 0
    for i, raw in enumerate(ws.iter_rows(min_row=2, values_only=True), start=2):
        if all(v in (None, '') for v in raw):
            continue
        row = dict(zip(head, raw))
        titre = text(row.get('Titre'))
        try:
            date_seance = as_date(row.get('Date'))
        except ValueError as exc:
            print(f'  Séance L{i} ignoree : {exc}')
            invalides += 1
            continue
        if not titre or not date_seance:
            print(f'  Séance L{i} ignoree : titre ou date manquant')
            invalides += 1
            continue

        groupe = groupes.setdefault(norm_title(titre), {
            'titre': titre,
            'dates': [],
            'classes': [],
            'description': '',
        })
        for classe in classes(row.get('Classes')):
            if classe not in groupe['classes']:
                groupe['classes'].append(classe)
        if date_seance not in groupe['dates']:
            groupe['dates'].append(date_seance)
        description = description_md(row.get('Description'))
        if description and not groupe['description']:
            groupe['description'] = description

    plan = []
    for groupe in groupes.values():
        groupe['dates'].sort()
        titre = groupe['titre']
        dates = groupe['dates']
        if not groupe['classes'] or not dates:
            invalides += 1
            continue

        valeurs = [('classes', groupe['classes'])]
        dates_attendues = [date_seance.isoformat() for date_seance in dates]

        chemin = find_seance_file(index, titre, dates)
        if chemin:
            fm_lines, _, _ = split_doc(chemin.read_text(encoding='utf-8'))
            _, data = parse_fm(fm_lines)
            dates_existantes = [
                ligne.strip().lstrip('-').strip().strip('"\'')
                for ligne in data.get('dates', ('block', []))[1]
                if ligne.strip()
            ]
            if len(dates) > 1 and dates_existantes != dates_attendues:
                valeurs += [('dates', dates), ('endDate', dates[-1])]
            contenu = update_doc(chemin, valeurs, groupe['description'])
            action = 'MAJ'
            nom = chemin.name
        else:
            base = f'{dates[0].isoformat()}--{slugify(titre)}'
            nom = f'{base}.md'
            n = 2
            while (CONTENT / nom).exists():
                nom = f'{base}-{n}.md'
                n += 1
            if len(dates) > 1:
                valeurs += [('dates', dates), ('endDate', dates[-1])]
            valeurs = [
                ('title', titre),
                ('categorie', 'Animation'),
                ('startDate', dates[0]),
                ('allDay', True),
            ] + valeurs
            contenu = front_matter(valeurs) + (f'\n{groupe["description"]}\n' if groupe['description'] else '')
            action = 'NEW'

        plan.append((action, nom, contenu, SEANCE_SHEET, 0, titre, dates[0]))

    return plan, invalides


def load_aliases():
    if not ALIASES_FILE.exists():
        return {}
    return json.loads(ALIASES_FILE.read_text(encoding='utf-8'))


def find_obsoletes(plan, seances_plan, aliases):
    entrees = plan + seances_plan
    conserves = {entree[1] for entree in entrees}
    clefs = set()
    for entree in entrees:
        _, _, _, _, _, titre, start = entree
        clefs.add(f'{start.isoformat()}|{norm_title(titre)}')
    for cle, stem in aliases.items():
        if cle in clefs:
            conserves.add(f'{stem}.md')

    obsoletes = []
    for path in sorted(CONTENT.glob('*.md')):
        if path.name in conserves:
            continue
        fm_lines, _, _ = split_doc(path.read_text(encoding='utf-8'))
        _, data = parse_fm(fm_lines)
        start = str(data.get('startDate', ('scalar', ''))[1])[:10]
        title = data.get('title', ('scalar', ''))[1].strip().strip('"')
        if start and title:
            obsoletes.append(path)
    return obsoletes


def build_values(row, categorie, ref, stage_url=None):
    start = as_date(row.get('Date début'))
    end = as_date(row.get('Date fin'))
    dec = text(row.get('Déplacement (O/N)')).upper()
    heb = text(row.get('Hébergement (O/N)')).upper()
    title = text(row.get('Titre'))
    values = [
        ('title', title),
        ('categorie', categorie),
    ]
    if categorie == 'Régate':
        values.append(('grade', text(row.get('Grade'))))
    if categorie == 'Stage':
        slug = slugify(title) or ref
        values += [
            ('url', stage_url or f'/stages/{slug}/'),
            ('lieu', text(row.get('Lieu'))),
            ('typeStage', text(row.get('Type'))),
        ]
    values += [
        ('classes', classes(row.get('Classes'))),
        ('startDate', start),
        ('allDay', True),
        ('endDate', end),
    ]
    if categorie == 'Régate':
        values += [
            ('clubOrganisateur', text(row.get('Club organisateur'))),
            ('deplacementClub', True if dec == 'O' else (False if dec == 'N' else None)),
            ('hebergementClub', True if heb == 'O' else (False if heb == 'N' else None)),
            ('coId', text(row.get('CO_ID'))),
            ('urlInscription', text(row.get('URL inscription'))),
            ('urlInfos', text(row.get('URL infos'))),
        ]
    return values


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('xlsx', nargs='?', default=str(DEFAULT_XLSX))
    ap.add_argument('--write', action='store_true', help='ecrire les fichiers')
    args = ap.parse_args()

    wb = load_workbook(args.xlsx, data_only=True)
    aliases = load_aliases()
    index = {}
    seances_index = {}
    for path in CONTENT.glob('*.md'):
        fm_lines, _, _ = split_doc(path.read_text(encoding='utf-8'))
        _, data = parse_fm(fm_lines)
        start = data.get('startDate', ('scalar', ''))[1]
        title = data.get('title', ('scalar', ''))[1].strip().strip('"')
        if start and title:
            index[(str(start)[:10], norm_title(title))] = path.stem
        if title:
            seances_index.setdefault(norm_title(title), []).append(path)

    created = updated = invalid = 0
    plan = []
    stage_counts = stage_title_counts(wb)
    stage_reserved = reserved_stage_slugs()
    used_stage_urls = set()

    for sheet_name, categorie in SHEETS.items():
        if sheet_name not in wb.sheetnames:
            print(f'onglet absent : {sheet_name}')
            continue
        ws = wb[sheet_name]
        head = [c.value for c in ws[1]]
        for i, raw in enumerate(ws.iter_rows(min_row=2, values_only=True), start=2):
            if all(v in (None, '') for v in raw):
                continue
            row = dict(zip(head, raw))
            for key in TECHNICAL_KEYS:
                row.pop(key, None)
            title = text(row.get('Titre'))
            try:
                start = as_date(row.get('Date début'))
            except ValueError as exc:
                print(f'  L{i} ignoree : {exc}')
                invalid += 1
                continue
            if not title or not start:
                print(f'  L{i} ignoree : titre ou date manquant')
                invalid += 1
                continue

            ref = f'{start.isoformat()}--{slugify(title)}'
            key = (start.isoformat(), norm_title(title))
            stem = ref if (CONTENT / f'{ref}.md').exists() else None
            if not stem:
                stem = aliases.get(f'{key[0]}|{key[1]}')
            if not stem:
                stem = index.get(key)

            stage_url = None
            if categorie == 'Stage':
                base_slug = slugify(title) or ref
                dated = (
                    base_slug in stage_reserved
                    or stage_counts.get(norm_title(title), 0) > 1
                )
                slug = f'{base_slug}-{start.isoformat()}' if dated else base_slug
                stage_url = f'/stages/{slug}/'
                n = 2
                while stage_url in used_stage_urls:
                    stage_url = f'/stages/{slug}-{n}/'
                    n += 1
                used_stage_urls.add(stage_url)

            values = build_values(row, categorie, ref, stage_url)
            body = description_md(row.get('Description'))
            if stem:
                path = CONTENT / f'{stem}.md'
                content = update_doc(path, values, body)
                action = 'MAJ'
                updated += 1
            else:
                base = ref
                n = 2
                while (CONTENT / f'{ref}.md').exists():
                    ref = f'{base}-{n}'
                    n += 1
                path = CONTENT / f'{ref}.md'
                content = front_matter(values) + (f'\n{body}\n' if body else '')
                action = 'NEW'
                created += 1
                index[key] = path.stem

            plan.append((action, path.name, content, sheet_name, i, title, start))

    print(f'\nA creer : {created}   a mettre a jour : {updated}   invalides : {invalid}')

    seances_plan, seances_invalid = build_seances(wb, seances_index)
    seances_new = sum(1 for entree in seances_plan if entree[0] == 'NEW')
    print(
        f'\nSéances : {len(seances_plan)} fiche(s) '
        f'({seances_new} a creer, {len(seances_plan) - seances_new} a mettre a jour), '
        f'invalides : {seances_invalid}'
    )

    sources_completes = all(sheet in wb.sheetnames for sheet in list(SHEETS) + [SEANCE_SHEET])
    obsoletes = find_obsoletes(plan, seances_plan, aliases) if sources_completes else []
    if not sources_completes:
        print('\nSuppression des fiches obsolètes désactivée : onglet(s) absent(s).')
    print(f'\nA supprimer : {len(obsoletes)} fiche(s) obsolète(s)')
    for path in obsoletes:
        print(f'  SUPPR {path.name}')

    survey_result = build_surveys(wb)
    surveys = None
    if survey_result is None:
        print(f'\nonglet absent : {SURVEY_SHEET} (sondages non modifies)')
    else:
        surveys, invalid_surveys = survey_result
        print(f'\nSondages : {len(surveys)} lien(s), {invalid_surveys} invalide(s)')

    if not args.write:
        print('\nSimulation : aucun fichier ecrit (ajouter --write).')
        for action, name, _, _, _, title, start in plan[:15]:
            print(f'  {action} {start}  {name}  ({title[:45]})')
        if len(plan) > 15:
            print(f'  ... et {len(plan) - 15} autres')
        for action, name, _, _, _, title, start in seances_plan[:15]:
            print(f'  {action} SEANCE {start}  {name}  ({title[:45]})')
        if len(seances_plan) > 15:
            print(f'  ... et {len(seances_plan) - 15} autre(s) séance(s)')
        return

    for _, name, content, _, _, _, _ in plan + seances_plan:
        (CONTENT / name).write_text(content, encoding='utf-8')
    print(f'\n{len(plan) + len(seances_plan)} fichier(s) ecrit(s) dans {CONTENT}')

    for path in obsoletes:
        path.unlink()
    print(f'{len(obsoletes)} fiche(s) obsolète(s) supprimée(s) dans {CONTENT}')

    if surveys is not None:
        SURVEYS_FILE.write_text(
            json.dumps(surveys, ensure_ascii=False, indent=2) + '\n',
            encoding='utf-8',
        )
        print(f'{len(surveys)} sondage(s) ecrit(s) dans {SURVEYS_FILE}')


if __name__ == '__main__':
    main()
