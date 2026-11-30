<?php
/**
 * Import Notion (cahier des charges, « Données et documentation ») : seule la
 * table des employés est importée, depuis un export CSV (grade, arrivée, nom,
 * numéro, naissance, UUID, RIB, permis, visite médicale). Permission team.import.
 *
 * Parcours (page reglages/import-notion.php) :
 *   1. Envoi du CSV. Le fichier n'est pas gardé sur le serveur (le site
 *      n'héberge aucun fichier) : ses lignes sont lues et gardées en session.
 *   2. Aperçu : les colonnes sont reconnues d'après leur titre (modifiable),
 *      chaque grade Notion est associé à un grade du site (« Expérimenté » →
 *      Mécano Expert, « Stagiaire » → Recrue…), chaque ligne est vérifiée.
 *   3. Import : un personnage actif par ligne retenue, sans compte Discord
 *      (account_id NULL, imported = 1), avec sa période d'embauche (date
 *      d'arrivée de Notion) et son grade. Une seule ligne au journal :
 *      l'annuler met les fiches importées à la corbeille.
 *
 * Rattachement : quand un employé importé se connecte, il dépose son dossier
 * comme tout le monde. À la validation, le gradé voit « correspond à l'employé
 * importé X » et clique sur « Rattacher » : le compte Discord est relié à la
 * fiche importée (grade et date d'arrivée gardés), les champs vides sont
 * complétés avec le dossier, les créneaux du dossier sont repris, et le
 * dossier en double est classé (refusé, avec un motif clair).
 */

declare(strict_types=1);

final class NotionImport
{
    public const SESSION_KEY = 'notion_import';
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ROWS = 500;

    /**
     * Champs du site : [libellé, titres de colonne reconnus (sans accents ni ponctuation)].
     * Le titre le plus long qui correspond l'emporte (« numero de compte » → RIB,
     * pas téléphone).
     */
    public const FIELDS = [
        'full_name'   => ['Nom complet (prénom et nom)', ['nom', 'name', 'nom complet', 'nom prenom', 'prenom nom', 'nom et prenom', 'prenom et nom', 'nom rp', 'identite', 'employe', 'personnage', 'nom du personnage']],
        'first_name'  => ['Prénom (colonne séparée)', ['prenom', 'first name', 'firstname']],
        'last_name'   => ['Nom de famille (colonne séparée)', ['nom de famille', 'last name', 'lastname', 'surname']],
        'grade'       => ['Grade', ['grade', 'rang', 'poste', 'role', 'fonction']],
        'hired_at'    => ['Date d\'arrivée', ['arrivee', 'date d arrivee', 'date arrivee', 'embauche', 'date d embauche', 'date embauche', 'entree', 'date d entree', 'recrutement', 'recrute le', 'arrive le']],
        'phone'       => ['Numéro de téléphone', ['numero', 'num', 'telephone', 'tel', 'phone', 'numero de telephone', 'n de telephone', 'portable']],
        'birth_date'  => ['Date de naissance', ['naissance', 'date de naissance', 'ne le', 'nee le', 'anniversaire', 'birthday', 'ddn']],
        'game_uuid'   => ['UUID (ID Skyfa)', ['uuid', 'id', 'id skyfa', 'skyfa', 'id en jeu', 'identifiant', 'id jeu']],
        'rib'         => ['RIB', ['rib', 'iban', 'compte bancaire', 'banque', 'numero de compte']],
        'license_url' => ['Permis (lien image)', ['permis', 'permis de conduire', 'license', 'licence', 'photo permis']],
        'medical_url' => ['Visite médicale (lien image)', ['visite medicale', 'visite', 'medical', 'medicale', 'certificat medical']],
        'status'      => ['Statut (facultatif : repère les partis)', ['statut', 'status', 'etat']],
    ];

    /** Noms de grades de l'ancien fichier → nom du site (anomalies relevées dans le cahier des charges). */
    private const GRADE_SYNONYMS = [
        'experimente' => 'expert', 'stagiaire' => 'recrue', 'mecanicien' => 'mecano',
        'copatron' => 'co patron', 'co-patron' => 'co patron', 'boss' => 'patron',
        'chef mecanicien' => 'chef mecano', 'apprentie' => 'apprenti',
    ];

    /** Valeurs de « Statut » qui veulent dire « ne travaille plus là ». */
    private const DEPARTED_WORDS = ['parti', 'partie', 'licencie', 'licenciee', 'vire', 'viree', 'demission', 'demissionne', 'mort', 'decede', 'ancien', 'ancienne', 'inactif', 'inactive', 'archive', 'depart'];

    private const MONTHS = [
        'january' => 1, 'jan' => 1, 'janvier' => 1, 'janv' => 1,
        'february' => 2, 'feb' => 2, 'fevrier' => 2, 'fevr' => 2, 'fev' => 2,
        'march' => 3, 'mar' => 3, 'mars' => 3,
        'april' => 4, 'apr' => 4, 'avril' => 4, 'avr' => 4,
        'may' => 5, 'mai' => 5,
        'june' => 6, 'jun' => 6, 'juin' => 6,
        'july' => 7, 'jul' => 7, 'juillet' => 7, 'juil' => 7,
        'august' => 8, 'aug' => 8, 'aout' => 8,
        'september' => 9, 'sep' => 9, 'sept' => 9, 'septembre' => 9,
        'october' => 10, 'oct' => 10, 'octobre' => 10,
        'november' => 11, 'nov' => 11, 'novembre' => 11,
        'december' => 12, 'dec' => 12, 'decembre' => 12,
    ];

    // =========================================================================
    // Outils
    // =========================================================================

    /** « Date d'arrivée » → « date d arrivee » : minuscules, sans accents ni ponctuation. */
    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'ç' => 'c',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'í' => 'i',
            'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae', 'ñ' => 'n', '°' => ' ',
        ]);
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s) ?? '';
        return trim($s);
    }

    private static function assertAllowed(): void
    {
        if (!Permissions::can('team.import')) {
            throw new DomainException('Ton grade ne te permet pas d\'importer des employés.');
        }
    }

    // =========================================================================
    // 1. Lecture du fichier
    // =========================================================================

    /**
     * Lit le CSV envoyé et le garde en session. Renvoie le nombre de lignes.
     * $file : une entrée de $_FILES.
     */
    public static function upload(array $file): int
    {
        self::assertAllowed();
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            throw new DomainException('Choisis le fichier CSV exporté depuis Notion.');
        }
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int) ($file['size'] ?? 0) > self::MAX_BYTES) {
            throw new DomainException('Fichier trop lourd (2 Mo au maximum). Exporte seulement la table des employés.');
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            throw new DomainException('Le fichier n\'a pas pu être envoyé. Réessaie.');
        }
        $name = (string) ($file['name'] ?? 'export.csv');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'zip') {
            throw new DomainException('Notion a exporté un .zip : ouvre-le et envoie le fichier .csv qu\'il contient (celui qui ne finit pas par « _all »).');
        }
        $content = (string) file_get_contents((string) $file['tmp_name']);
        [$headers, $rows] = self::parse($content);
        $_SESSION[self::SESSION_KEY] = ['file' => mb_substr($name, 0, 120), 'headers' => $headers, 'rows' => $rows, 'at' => time()];
        return count($rows);
    }

    /** Fichier lu, en attente d'import (ou null). */
    public static function pending(): ?array
    {
        $data = $_SESSION[self::SESSION_KEY] ?? null;
        return is_array($data) && isset($data['headers'], $data['rows']) ? $data : null;
    }

    public static function forgetFile(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /**
     * Découpe le CSV : [titres des colonnes, lignes (tableaux de textes)].
     * Gère le BOM, l'encodage Windows, le séparateur virgule / point-virgule /
     * tabulation et les cellules sur plusieurs lignes.
     */
    public static function parse(string $content): array
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        if (trim($content) === '') {
            throw new DomainException('Le fichier est vide.');
        }

        // Séparateur : celui qui revient le plus sur la première ligne (hors guillemets).
        $first = strtok($content, "\r\n") ?: '';
        $outside = preg_replace('/"[^"]*"/', '', $first) ?? $first;
        $delims = [',' => substr_count($outside, ','), ';' => substr_count($outside, ';'), "\t" => substr_count($outside, "\t")];
        arsort($delims);
        $delim = (string) array_key_first($delims);

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $content);
        rewind($fh);
        $headers = null;
        $rows = [];
        while (($cells = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            $cells = array_map(fn ($c) => trim((string) $c), $cells);
            if (implode('', $cells) === '') {
                continue;
            }
            if ($headers === null) {
                $headers = $cells;
                continue;
            }
            $rows[] = array_pad(array_slice($cells, 0, count($headers)), count($headers), '');
            if (count($rows) > self::MAX_ROWS) {
                fclose($fh);
                throw new DomainException('Plus de ' . self::MAX_ROWS . ' lignes : ce n\'est sans doute pas la table des employés.');
            }
        }
        fclose($fh);

        if ($headers === null || count($headers) < 2) {
            throw new DomainException('Ce fichier ne ressemble pas à un export CSV de Notion (une seule colonne trouvée).');
        }
        // Titres vides ou en double : on les rend uniques pour les reconnaître.
        $seen = [];
        foreach ($headers as $i => $h) {
            $h = $h === '' ? 'Colonne ' . ($i + 1) : $h;
            $base = $h;
            $n = 2;
            while (isset($seen[$h])) {
                $h = $base . ' (' . $n++ . ')';
            }
            $seen[$h] = true;
            $headers[$i] = $h;
        }
        if ($rows === []) {
            throw new DomainException('Le fichier ne contient que la ligne des titres : aucun employé à importer.');
        }
        return [$headers, $rows];
    }

    // =========================================================================
    // 2. Correspondances
    // =========================================================================

    /** Colonnes reconnues d'après leur titre : [champ => index de colonne]. */
    public static function guessMapping(array $headers): array
    {
        $candidates = []; // [score, champ, colonne]
        foreach ($headers as $col => $title) {
            $h = self::norm((string) $title);
            if ($h === '') {
                continue;
            }
            foreach (self::FIELDS as $field => [, $aliases]) {
                foreach ($aliases as $alias) {
                    if ($h === $alias) {
                        $candidates[] = [1000 + strlen($alias), $field, $col];
                    } elseif (preg_match('/(^| )' . preg_quote($alias, '/') . '( |$)/', $h)) {
                        $candidates[] = [strlen($alias), $field, $col];
                    }
                }
            }
        }
        usort($candidates, fn ($a, $b) => $b[0] <=> $a[0]);
        $map = [];
        $used = [];
        foreach ($candidates as [, $field, $col]) {
            if (!isset($map[$field]) && !isset($used[$col])) {
                $map[$field] = $col;
                $used[$col] = true;
            }
        }
        // « Prénom » + « Nom » en deux colonnes : « Nom » est le nom de famille.
        if (isset($map['first_name'], $map['full_name']) && !isset($map['last_name'])) {
            $map['last_name'] = $map['full_name'];
            unset($map['full_name']);
        }
        return $map;
    }

    /** Correspondance envoyée par le formulaire (index de colonne, ou vide). */
    public static function mappingFromPost(array $post, array $headers): array
    {
        $map = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $v = $post['map'][$field] ?? '';
            if (is_string($v) && $v !== '' && ctype_digit($v) && (int) $v < count($headers)) {
                $map[$field] = (int) $v;
            }
        }
        return $map;
    }

    /** Grades internes du site (pas les grades externes). */
    public static function siteGrades(): array
    {
        return Database::fetchAll(
            'SELECT g.id, g.name, g.color, g.position, g.subject_to_slot, p.name AS pole_name
             FROM grades g LEFT JOIN poles p ON p.id = g.pole_id
             WHERE g.is_external = 0 AND g.deleted_at IS NULL ORDER BY g.position'
        );
    }

    /** Grade du site qui correspond à un grade Notion, ou null. */
    public static function guessGrade(string $value, array $grades): ?int
    {
        $v = self::norm($value);
        if ($v === '') {
            return null;
        }
        $syn = fn (string $s): string => trim(preg_replace('/\s+/', ' ', strtr(' ' . $s . ' ', array_combine(
            array_map(fn ($k) => ' ' . $k . ' ', array_keys(self::GRADE_SYNONYMS)),
            array_map(fn ($k) => ' ' . $k . ' ', array_values(self::GRADE_SYNONYMS))
        ))) ?? $s);
        $byName = [];
        foreach ($grades as $g) {
            $byName[self::norm($g['name'])] = (int) $g['id'];
        }
        foreach ([$v, $syn($v)] as $try) {
            if (isset($byName[$try])) {
                return $byName[$try];
            }
            // « Expert » seul → « Mécano Expert », s'il n'y a qu'un grade qui finit ainsi.
            $ends = array_values(array_filter(array_keys($byName), fn ($n) => str_ends_with($n, ' ' . $try)));
            if (count($ends) === 1) {
                return $byName[$ends[0]];
            }
        }
        return null;
    }

    /** Valeurs distinctes de la colonne grade : [valeur => nombre de lignes]. */
    public static function gradeValues(array $rows, array $map): array
    {
        if (!isset($map['grade'])) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $v = trim((string) ($r[$map['grade']] ?? ''));
            if ($v !== '') {
                $out[$v] = ($out[$v] ?? 0) + 1;
            }
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /** [valeur Notion => id de grade du site, ou 0 = ne pas importer]. */
    public static function gradeMap(array $values, array $grades, ?array $post): array
    {
        $valid = array_map(fn ($g) => (int) $g['id'], $grades);
        $out = [];
        foreach (array_keys($values) as $i => $v) {
            $posted = $post['grade'][$i] ?? null;
            if (is_string($posted) && ctype_digit($posted) && ($posted === '0' || in_array((int) $posted, $valid, true))) {
                $out[$v] = (int) $posted;
            } else {
                $out[$v] = self::guessGrade((string) $v, $grades) ?? 0;
            }
        }
        return $out;
    }

    // =========================================================================
    // Nettoyage des valeurs
    // =========================================================================

    /** Date Notion → AAAA-MM-JJ, ou null. Gère « November 3, 2026 », « 3 novembre 2026 », « 03/11/2026 », « 2026/11/03 », les plages « … → … » et l'heure. */
    public static function parseDate(string $raw, bool $dayFirst = true): ?string
    {
        $s = trim($raw);
        if ($s === '') {
            return null;
        }
        $s = preg_split('/\s*(?:→|->)\s*/u', $s)[0];
        $s = ltrim($s, '@ ');
        $y = $m = $d = null;
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $s, $x)) {
            [$y, $m, $d] = [(int) $x[1], (int) $x[2], (int) $x[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2,4})\b/', $s, $x)) {
            [$d, $m, $y] = $dayFirst ? [(int) $x[1], (int) $x[2], (int) $x[3]] : [(int) $x[2], (int) $x[1], (int) $x[3]];
            if ($y < 100) {
                $y += $y > (int) date('y') + 1 ? 1900 : 2000;
            }
        } else {
            $n = self::norm($s);
            if (preg_match('/^([a-z]+) (\d{1,2}) (\d{4})/', $n, $x) && isset(self::MONTHS[$x[1]])) {        // November 3, 2026
                [$m, $d, $y] = [self::MONTHS[$x[1]], (int) $x[2], (int) $x[3]];
            } elseif (preg_match('/^(?:[a-z]+ )?(\d{1,2})(?: ?er)? ([a-z]+) (\d{4})/', $n, $x) && isset(self::MONTHS[$x[2]])) { // (mardi) 3 novembre 2026
                [$d, $m, $y] = [(int) $x[1], self::MONTHS[$x[2]], (int) $x[3]];
            }
        }
        if ($y === null || !checkdate($m, $d, $y) || $y < 1900 || $y > 2100) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    /**
     * Ordre des dates « 04/09/2026 » d'une colonne : jour/mois (français) ou
     * mois/jour (Notion réglé en anglais). Une valeur comme 25/10 ou 10/25
     * tranche ; sinon jour/mois, signalé comme ambigu.
     * Renvoie [champ => ['day_first' => bool, 'ambiguous' => bool]].
     */
    public static function dateOrder(array $rows, array $map): array
    {
        $out = [];
        foreach (['hired_at', 'birth_date'] as $f) {
            $dayFirst = null;
            $seen = false;
            if (isset($map[$f])) {
                foreach ($rows as $r) {
                    if (preg_match('/^\s*(\d{1,2})[-\/.](\d{1,2})[-\/.]\d{2,4}/', (string) ($r[$map[$f]] ?? ''), $x)) {
                        $seen = true;
                        if ((int) $x[1] > 12 && (int) $x[2] <= 12) {
                            $dayFirst = true;
                            break;
                        }
                        if ((int) $x[2] > 12 && (int) $x[1] <= 12) {
                            $dayFirst = false;
                            break;
                        }
                    }
                }
            }
            $out[$f] = ['day_first' => $dayFirst ?? true, 'ambiguous' => $seen && $dayFirst === null];
        }
        return $out;
    }

    /** Premier lien d'une cellule « fichiers » de Notion (plusieurs liens séparés par des virgules). */
    private static function firstUrl(string $raw): string
    {
        if (preg_match('~https?://[^\s,"<>]+~i', $raw, $x)) {
            return rtrim($x[0], ').;');
        }
        return trim($raw);
    }

    /**
     * Ligne nettoyée + avertissements.
     * ['data' => [...], 'warnings' => [...], 'error' => ?string]
     */
    public static function cleanRow(array $row, array $map, array $order = []): array
    {
        $get = fn (string $f): string => isset($map[$f]) ? trim((string) ($row[$map[$f]] ?? '')) : '';
        $warn = [];
        $data = [];

        // Nom.
        $first = preg_replace('/\s+/u', ' ', $get('first_name')) ?? '';
        $last  = preg_replace('/\s+/u', ' ', $get('last_name')) ?? '';
        if ($first === '' && $last === '') {
            $full = preg_replace('/\s+/u', ' ', $get('full_name')) ?? '';
            if ($full !== '') {
                $parts = explode(' ', $full, 2);
                $first = $parts[0];
                $last  = $parts[1] ?? '';
            }
        }
        if ($first === '' && $last !== '') {
            [$first, $last] = [$last, ''];
        }
        if ($first === '') {
            return ['data' => [], 'warnings' => [], 'error' => 'Nom vide'];
        }
        if ($last === '') {
            $warn[] = 'pas de nom de famille';
        }
        $data['first_name'] = mb_substr($first, 0, 64);
        $data['last_name'] = mb_substr($last, 0, 64);

        // Téléphone.
        $phone = preg_replace('/\s+/', ' ', $get('phone')) ?? '';
        if ($phone !== '' && (!preg_match('/^[0-9+().\s-]{3,32}$/', $phone) || preg_match_all('/\d/', $phone) < 3)) {
            $warn[] = 'téléphone illisible (« ' . mb_substr($phone, 0, 30) . ' ») : laissé vide';
            $phone = '';
        }
        $data['phone'] = $phone === '' ? null : $phone;

        // Dates.
        foreach (['birth_date' => 'date de naissance', 'hired_at' => 'date d\'arrivée'] as $f => $label) {
            $raw = $get($f);
            $date = self::parseDate($raw, $order[$f]['day_first'] ?? true);
            if ($raw !== '' && $date === null) {
                $warn[] = $label . ' illisible (« ' . mb_substr($raw, 0, 30) . ' »)';
            }
            $data[$f] = $date;
        }
        if ($data['birth_date'] !== null && $data['birth_date'] > date('Y-m-d')) {
            $warn[] = 'date de naissance dans le futur : laissée vide';
            $data['birth_date'] = null;
        }
        if ($data['hired_at'] === null) {
            $warn[] = 'arrivée inconnue : aujourd\'hui';
        } elseif ($data['hired_at'] > date('Y-m-d')) {
            $warn[] = 'arrivée dans le futur : aujourd\'hui';
            $data['hired_at'] = null;
        }

        // UUID et RIB : chiffres uniquement.
        foreach (['game_uuid' => ['UUID', 20], 'rib' => ['RIB', 64]] as $f => [$label, $max]) {
            $raw = $get($f);
            $digits = preg_replace('/\D+/', '', $raw) ?? '';
            if ($raw !== '' && $digits === '') {
                $warn[] = $label . ' sans chiffres (« ' . mb_substr($raw, 0, 30) . ' ») : laissé vide';
            } elseif (strlen($digits) > $max) {
                $warn[] = $label . ' trop long : laissé vide';
                $digits = '';
            } elseif ($digits !== preg_replace('/\s+/', '', $raw)) {
                $warn[] = $label . ' nettoyé (chiffres gardés : ' . $digits . ')';
            }
            $data[$f] = $digits === '' ? null : $digits;
        }

        // Images : liens directs hors Discord, sinon à redemander.
        foreach (['license_url' => 'permis', 'medical_url' => 'visite médicale'] as $f => $label) {
            $raw = $get($f);
            $url = self::firstUrl($raw);
            $data[$f] = null;
            if ($url === '') {
                continue;
            }
            if (!preg_match('~^https?://~i', $url)) {
                $warn[] = 'lien ' . $label . ' inutilisable (fichier stocké dans Notion) : à redemander';
            } elseif (str_contains($url, 'amazonaws.com') || str_contains($url, 'notion.so') || str_contains($url, 'notion-static')) {
                $warn[] = 'lien ' . $label . ' hébergé par Notion (il expire) : à redemander';
            } elseif (($why = Signup::checkImageUrl($url)) !== null) {
                $warn[] = 'lien ' . $label . ' refusé : ' . mb_strtolower(mb_substr($why, 0, 1)) . mb_substr(rtrim($why, '.'), 1) . ' — à redemander';
            } else {
                $data[$f] = $url;
            }
        }

        // Statut Notion (facultatif).
        $status = self::norm($get('status'));
        $data['looks_departed'] = false;
        foreach (self::DEPARTED_WORDS as $w) {
            if ($status !== '' && preg_match('/(^| )' . $w . '( |$)/', $status)) {
                $data['looks_departed'] = true;
                break;
            }
        }
        $data['grade_raw'] = $get('grade');

        return ['data' => $data, 'warnings' => $warn, 'error' => null];
    }

    // =========================================================================
    // Aperçu
    // =========================================================================

    /**
     * Aperçu ligne par ligne.
     * Chaque entrée : ['n' => n° de ligne, 'data', 'warnings', 'error' => raison
     * de ne pas importer (null = importable), 'grade_id', 'default_skip' => bool].
     */
    public static function preview(array $rows, array $map, array $gradeMap): array
    {
        // Employés déjà sur le site (en attente ou actifs) : par UUID et par nom.
        $byUuid = [];
        $byName = [];
        foreach (Database::fetchAll(
            "SELECT id, first_name, last_name, game_uuid, status, imported FROM characters
             WHERE deleted_at IS NULL AND status IN ('pending','active')"
        ) as $c) {
            if ($c['game_uuid'] !== null && $c['game_uuid'] !== '') {
                $byUuid[$c['game_uuid']] = $c;
            }
            $byName[self::norm($c['first_name'] . ' ' . $c['last_name'])] = $c;
        }

        $out = [];
        $seenUuid = [];
        $seenName = [];
        $order = self::dateOrder($rows, $map);
        foreach ($rows as $i => $row) {
            $r = self::cleanRow($row, $map, $order);
            $r['n'] = $i + 2; // ligne 1 = titres
            $r['grade_id'] = 0;
            $r['default_skip'] = false;
            if ($r['error'] === null) {
                $d = $r['data'];
                $name = self::norm($d['first_name'] . ' ' . $d['last_name']);
                $gid = $d['grade_raw'] === '' ? 0 : ($gradeMap[$d['grade_raw']] ?? 0);
                $r['grade_id'] = $gid;
                if ($d['grade_raw'] === '') {
                    $r['error'] = 'Grade vide';
                } elseif ($gid === 0) {
                    $r['error'] = 'Grade « ' . $d['grade_raw'] . ' » non associé';
                } elseif ($d['game_uuid'] !== null && isset($byUuid[$d['game_uuid']]) && $byUuid[$d['game_uuid']]['status'] === 'active') {
                    $c = $byUuid[$d['game_uuid']];
                    $r['error'] = 'Déjà sur le site (même UUID : ' . $c['first_name'] . ' ' . $c['last_name'] . ')';
                } elseif (isset($byName[$name]) && $byName[$name]['status'] === 'active') {
                    $r['error'] = 'Déjà sur le site (même nom)';
                } elseif ($d['game_uuid'] !== null && isset($seenUuid[$d['game_uuid']])) {
                    $r['error'] = 'En double dans le fichier (même UUID que la ligne ' . $seenUuid[$d['game_uuid']] . ')';
                } elseif (isset($seenName[$name])) {
                    $r['error'] = 'En double dans le fichier (même nom que la ligne ' . $seenName[$name] . ')';
                }
                if ($r['error'] === null) {
                    if ($d['game_uuid'] !== null) {
                        $seenUuid[$d['game_uuid']] = $r['n'];
                    }
                    $seenName[$name] = $r['n'];
                    if ($d['looks_departed']) {
                        $r['default_skip'] = true;
                        $r['warnings'][] = 'marqué comme parti dans Notion : décoché par défaut';
                    }
                    if ($d['game_uuid'] === null) {
                        $r['warnings'][] = 'pas d\'UUID : le rattachement se fera par le nom';
                    }
                    if (($d['game_uuid'] !== null && isset($byUuid[$d['game_uuid']])) || isset($byName[$name])) {
                        $r['warnings'][] = 'un dossier d\'inscription est déjà en attente pour cette personne : après l\'import, rattache-le à sa fiche (page Équipe)';
                    }
                }
            }
            $out[] = $r;
        }
        return $out;
    }

    /** Lignes cochées : celles envoyées par le formulaire, ou le choix par défaut au premier affichage. */
    public static function selected(array $preview, ?array $post): array
    {
        $sel = [];
        foreach ($preview as $i => $r) {
            if ($r['error'] !== null) {
                continue;
            }
            $sel[$i] = $post === null ? !$r['default_skip'] : !empty($post['row'][$i]);
        }
        return $sel;
    }

    // =========================================================================
    // 3. Import
    // =========================================================================

    /** Crée les employés cochés. Renvoie le message de confirmation. */
    public static function import(array $actor, array $preview, array $selected): string
    {
        self::assertAllowed();
        $todo = array_filter($preview, fn ($r, $i) => $r['error'] === null && !empty($selected[$i]), ARRAY_FILTER_USE_BOTH);
        if ($todo === []) {
            throw new DomainException('Aucune ligne cochée à importer.');
        }
        $gradeNames = [];
        foreach (Signup::assignableGrades($actor) as $g) {
            $gradeNames[(int) $g['id']] = $g['name'];
        }
        $file = (string) (self::pending()['file'] ?? 'export Notion');
        $actorId = (int) $actor['id'];
        $now = now();
        $ids = [];
        $names = [];

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            foreach ($todo as $r) {
                $d = $r['data'];
                $gid = (int) $r['grade_id'];
                if (!isset($gradeNames[$gid])) {
                    throw new DomainException('Le grade associé à la ligne ' . $r['n'] . ' n\'existe plus ou est au-dessus du tien : recharge l\'aperçu.');
                }
                $hired = ($d['hired_at'] ?? null) !== null ? $d['hired_at'] . ' 00:00:00' : $now;
                Database::query(
                    "INSERT INTO characters (account_id, first_name, last_name, phone, birth_date, game_uuid, rib, license_url, medical_url,
                                             status, grade_id, reviewed_by, reviewed_at, imported, created_at)
                     VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, 1, ?)",
                    [$d['first_name'], $d['last_name'], $d['phone'], $d['birth_date'], $d['game_uuid'], $d['rib'],
                     $d['license_url'], $d['medical_url'], $gid, $actorId, $now, $now]
                );
                $cid = Database::lastId();
                Database::query(
                    'INSERT INTO employment_periods (character_id, hired_at, hired_by, created_at) VALUES (?, ?, ?, ?)',
                    [$cid, $hired, $actorId, $now]
                );
                Database::query(
                    'INSERT INTO character_grade_history (character_id, grade_id, starts_at, changed_by) VALUES (?, ?, ?, ?)',
                    [$cid, $gid, $hired, $actorId]
                );
                $ids[] = $cid;
                $names[] = trim($d['first_name'] . ' ' . $d['last_name']) . ' (' . $gradeNames[$gid] . ')';
            }
            ActivityLog::record(
                'import.notion', null, null, null,
                ['characters' => $ids, 'file' => $file, 'names' => $names],
                'Import Notion : ' . count($ids) . ' employé' . (count($ids) > 1 ? 's' : '') . ' (' . $file . ')'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::forgetFile();
        Compta::forget();
        return count($ids) . ' employé' . (count($ids) > 1 ? 's importés' : ' importé')
            . '. Ils apparaissent dans la page Équipe, sans compte Discord : à leur première connexion, ils déposent leur dossier et un gradé le rattache à leur fiche.';
    }

    /** Imports déjà faits (journal), du plus récent au plus ancien. */
    public static function history(): array
    {
        return array_map(function ($r) {
            $r['after'] = json_decode((string) $r['after_data'], true) ?: [];
            return $r;
        }, Database::fetchAll(
            "SELECT l.id, l.created_at, l.summary, l.after_data, l.undone_at,
                    COALESCE(NULLIF(a.discord_global_name, ''), a.discord_username) AS author_name
             FROM activity_log l LEFT JOIN accounts a ON a.id = l.account_id
             WHERE l.action = 'import.notion' ORDER BY l.id DESC LIMIT 20"
        ));
    }

    /** Employés importés pas encore rattachés à un compte Discord. */
    public static function unlinked(): array
    {
        return Database::fetchAll(
            "SELECT c.id, c.first_name, c.last_name, c.game_uuid, c.phone, g.name AS grade_name, g.color AS grade_color,
                    (SELECT ep.hired_at FROM employment_periods ep WHERE ep.character_id = c.id AND ep.deleted_at IS NULL ORDER BY ep.hired_at DESC LIMIT 1) AS hired_at
             FROM characters c LEFT JOIN grades g ON g.id = c.grade_id
             WHERE c.imported = 1 AND c.account_id IS NULL AND c.status = 'active' AND c.deleted_at IS NULL
             ORDER BY g.position, c.first_name, c.last_name"
        );
    }

    public static function unlinkedCount(): int
    {
        return (int) Database::value(
            "SELECT COUNT(*) FROM characters WHERE imported = 1 AND account_id IS NULL AND status = 'active' AND deleted_at IS NULL"
        );
    }

    // =========================================================================
    // Rattachement d'un dossier à un employé importé
    // =========================================================================

    /**
     * Employés importés non rattachés qui ressemblent à ce dossier en attente :
     * [['person' => ligne, 'why' => 'même UUID' | 'même nom']], meilleurs d'abord.
     */
    public static function matchesFor(array $pending, ?array $unlinked = null): array
    {
        $unlinked ??= self::unlinked();
        $name = self::norm($pending['first_name'] . ' ' . $pending['last_name']);
        $out = [];
        foreach ($unlinked as $u) {
            $sameUuid = $pending['game_uuid'] !== null && $pending['game_uuid'] !== '' && $u['game_uuid'] === $pending['game_uuid'];
            $sameName = self::norm($u['first_name'] . ' ' . $u['last_name']) === $name;
            if ($sameUuid || $sameName) {
                $out[] = ['person' => $u, 'why' => $sameUuid && $sameName ? 'même UUID et même nom' : ($sameUuid ? 'même UUID' : 'même nom')];
            }
        }
        usort($out, fn ($a, $b) => strlen($b['why']) <=> strlen($a['why']));
        return $out;
    }

    /**
     * Relie le compte Discord d'un dossier en attente à un employé importé.
     * Le dossier en double est classé (refusé avec un motif), la fiche importée
     * garde son grade et sa date d'arrivée, ses champs vides sont complétés par
     * le dossier, et elle reprend les créneaux du dossier si elle n'en a pas.
     */
    public static function link(array $reviewer, int $pendingId, int $importedId): string
    {
        if (!Permissions::can('team.validate_signup')) {
            throw new DomainException('Ton grade ne te permet pas de traiter les inscriptions.');
        }
        $pdo = Database::pdo();
        $now = now();
        $by = (int) $reviewer['id'];
        $pdo->beginTransaction();
        try {
            $dossier = Database::fetch('SELECT * FROM characters WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$pendingId]);
            if ($dossier === null || $dossier['status'] !== 'pending' || $dossier['account_id'] === null) {
                throw new DomainException('Ce dossier a déjà été traité par quelqu\'un d\'autre.');
            }
            if ((int) $dossier['account_id'] === $by && (int) $reviewer['is_superadmin'] !== 1) {
                throw new DomainException('Tu ne peux pas traiter ton propre dossier.');
            }
            $target = Database::fetch('SELECT * FROM characters WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$importedId]);
            if ($target === null || (int) $target['imported'] !== 1 || $target['account_id'] !== null || $target['status'] !== 'active') {
                throw new DomainException('Cet employé importé n\'est plus disponible (déjà rattaché, parti ou à la corbeille).');
            }

            // 1. Le dossier en double est classé (libère la place « un seul personnage en cours »).
            $note = 'Rattaché à la fiche importée de Notion : ' . trim($target['first_name'] . ' ' . $target['last_name']);
            Database::query(
                "UPDATE characters SET status = 'refused', review_note = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?",
                [$note, $by, $now, $now, $pendingId]
            );

            // 2. La fiche importée reçoit le compte, et les champs vides sont complétés.
            $filled = [];
            foreach (['phone', 'birth_date', 'game_uuid', 'rib', 'license_url'] as $f) {
                if (($target[$f] ?? null) === null || $target[$f] === '') {
                    if (($dossier[$f] ?? null) !== null && $dossier[$f] !== '') {
                        $filled[$f] = $dossier[$f];
                    }
                }
            }
            $sets = 'account_id = ?, updated_at = ?';
            $params = [(int) $dossier['account_id'], $now];
            foreach ($filled as $f => $v) {
                $sets .= ", \"$f\" = ?";
                $params[] = $v;
            }
            $params[] = $importedId;
            Database::query("UPDATE characters SET $sets WHERE id = ?", $params);

            // 3. Créneaux : ceux du dossier, si la fiche importée n'en a pas encore.
            $slotIds = [];
            if (Signup::currentSlots($importedId) === []) {
                foreach (Signup::currentSlots($pendingId) as $day => $slotId) {
                    Database::query(
                        'INSERT INTO character_slot_assignments (character_id, weekday, slot_id, valid_from, created_by) VALUES (?, ?, ?, ?, ?)',
                        [$importedId, $day, $slotId, $now, $by]
                    );
                    $slotIds[] = Database::lastId();
                }
            }

            $before = ['account_id' => null];
            foreach ($filled as $f => $_) {
                $before[$f] = $target[$f];
            }
            ActivityLog::record(
                'import.link', 'characters', $importedId,
                $before,
                ['account_id' => (int) $dossier['account_id']] + $filled + ['dossier_id' => $pendingId, 'slot_assignment_ids' => $slotIds],
                'Dossier rattaché à l\'employé importé ' . trim($target['first_name'] . ' ' . $target['last_name'])
            );
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            if (Database::isDuplicate($e)) {
                throw new DomainException('Ce compte Discord a déjà un autre personnage en cours.');
            }
            throw $e;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Permissions::forget();
        Compta::forget();
        return 'Dossier rattaché : ' . trim($target['first_name'] . ' ' . $target['last_name'])
            . ' a maintenant accès au site, avec son grade et sa date d\'arrivée de Notion.'
            . ($filled !== [] ? ' Champs complétés avec le dossier : ' . count($filled) . '.' : '')
            . ($slotIds !== [] ? ' Créneaux repris du dossier.' : '');
    }

    // =========================================================================
    // Annulation (journal)
    // =========================================================================

    /** Plan d'annulation d'un import : [lignes à mettre à la corbeille, noms gardés (déjà rattachés)]. */
    public static function undoImportPlan(array $after): array
    {
        $ids = array_map('intval', $after['characters'] ?? []);
        if ($ids === []) {
            return [[], []];
        }
        $in = implode(',', $ids);
        $trash = [];
        $kept = [];
        foreach (Database::fetchAll("SELECT id, first_name, last_name, account_id, deleted_at FROM characters WHERE id IN ($in)") as $c) {
            if ($c['deleted_at'] !== null) {
                continue;
            }
            if ($c['account_id'] !== null) {
                $kept[] = trim($c['first_name'] . ' ' . $c['last_name']);
            } else {
                $trash[] = $c;
            }
        }
        return [$trash, $kept];
    }

    /** Met à la corbeille les fiches d'un import (non rattachées). */
    public static function undoImport(array $trash): void
    {
        if ($trash === []) {
            return;
        }
        $in = implode(',', array_map(fn ($c) => (int) $c['id'], $trash));
        Database::query("UPDATE characters SET deleted_at = ?, updated_at = ? WHERE id IN ($in) AND deleted_at IS NULL AND account_id IS NULL", [now(), now()]);
        Compta::forget();
    }

    /** Défait un rattachement : la fiche importée redevient sans compte, le dossier repasse en attente. */
    public static function unlink(int $importedId, array $before, array $after): void
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $c = Database::fetch('SELECT * FROM characters WHERE id = ? FOR UPDATE', [$importedId]);
            if ($c === null || (int) $c['account_id'] !== (int) ($after['account_id'] ?? 0)) {
                throw new DomainException('La fiche n\'est plus rattachée à ce compte.');
            }
            $sets = 'account_id = NULL, updated_at = ?';
            $params = [now()];
            foreach ($before as $f => $v) {
                if ($f !== 'account_id' && in_array($f, ['phone', 'birth_date', 'game_uuid', 'rib', 'license_url'], true)
                    && (string) ($c[$f] ?? '') === (string) ($after[$f] ?? '')) {
                    $sets .= ", \"$f\" = ?";
                    $params[] = $v;
                }
            }
            $params[] = $importedId;
            Database::query("UPDATE characters SET $sets WHERE id = ?", $params);
            $slotIds = array_map('intval', $after['slot_assignment_ids'] ?? []);
            if ($slotIds !== []) {
                // Créneaux repris du dossier : clos sans durée (l'historique reste lisible).
                Database::query(
                    'UPDATE character_slot_assignments SET valid_to = valid_from WHERE id IN (' . implode(',', $slotIds) . ') AND character_id = ? AND valid_to IS NULL',
                    [$importedId]
                );
            }
            $dossierId = (int) ($after['dossier_id'] ?? 0);
            if ($dossierId > 0) {
                Database::query(
                    "UPDATE characters SET status = 'pending', review_note = NULL, reviewed_by = NULL, reviewed_at = NULL, updated_at = ?
                     WHERE id = ? AND status = 'refused' AND deleted_at IS NULL",
                    [now(), $dossierId]
                );
            }
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            if (Database::isDuplicate($e)) {
                throw new DomainException('Le joueur a déposé un autre dossier depuis : impossible de remettre l\'ancien en attente.');
            }
            throw $e;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Permissions::forget();
        Compta::forget();
    }
}
