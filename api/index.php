<?php
// Serverns ingång. Sidorna anropar api/index.php?do=<vad> och får svar som JSON.
declare(strict_types=1);
require __DIR__ . '/lib.php';

$do = (string)($_GET['do'] ?? '');
$metod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = [];
if ($metod === 'POST') {
    // Kräver JSON. Det gör att andra sajter inte kan skicka in formulär i någons namn.
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) svara(['fel' => 'Fel format.'], 415);
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) svara(['fel' => 'Fel format.'], 400);
}

try {
    switch ("$metod $do") {
        // ----- öppet för alla -----
        case 'GET schema':
            // En vecka i taget: vecka=0 är denna vecka, 1 nästa och så vidare, högst 12 veckor fram.
            // vecka=forsta: första veckan med träning, till exempel vid terminsstart.
            $idag = new DateTimeImmutable('today');
            $denna = $idag->modify('-' . ((int)$idag->format('N') - 1) . ' day');
            if (($_GET['vecka'] ?? '') === 'forsta') {
                for ($n = 0; $n < 12 && !kommande_pass(7, $denna->modify("+$n week")); $n++);
            } else {
                $n = max(0, min(12, (int)($_GET['vecka'] ?? 0)));
            }
            $mandag = $denna->modify("+$n week");
            svara([
                'n' => $n, 'vecka' => (int)$mandag->format('W'), 'fran' => $mandag->format('Y-m-d'),
                'till' => $mandag->modify('+6 day')->format('Y-m-d'), 'sista' => $n >= 12,
                'pass' => array_map(fn($p) => [
                    'datum' => $p['datum'], 'tid' => $p['tid'], 'grupp' => $p['grupp'], 'kategori' => $p['kategori'],
                    'extra' => $p['extra'], 'installt' => $p['installt'], 'orsak' => $p['orsak'],
                    'ledare' => array_column($p['ledare'], 'namn'),
                ], kommande_pass(7, $mandag)),
            ]);

        case 'POST anmalan':
            // Föräldern får svar direkt; mejlen skickas efteråt så att formuläret inte behöver vänta.
            $mejl = ta_emot_anmalan($in);
            svara_och_fortsatt(['ok' => true]);
            try {
                foreach ($mejl as [$till, $amne, $text]) skicka_mejl($till, $amne, $text);
            } catch (Throwable $e) {
                error_log('Mejl efter anmälan: ' . $e); // svaret är redan skickat
            }
            exit;

        case 'GET grupper':
            svara(['grupper' => aktuella_grupper()]);

        case 'POST overgang':
            // Nuvarande medlem som går över från den gamla klubben. Svar direkt, mejl efteråt.
            $mejl = ta_emot_overgang($in);
            svara_och_fortsatt(['ok' => true]);
            try {
                foreach ($mejl as [$till, $amne, $text]) skicka_mejl($till, $amne, $text);
            } catch (Throwable $e) {
                error_log('Mejl efter övergång: ' . $e);
            }
            exit;

        // ----- admin, med lösenord -----
        case 'POST login':
            // Två lösenord: admin (allt) och tränare (bara fliken Pass).
            starta_session();
            $losen = (string)($in['losen'] ?? '');
            $roll = null;
            foreach (['admin' => 'admin_losen_hash', 'tranare' => 'tranare_losen_hash'] as $r => $nyckel) {
                $hash = (string)(konfig()[$nyckel] ?? '');
                if ($hash !== '' && password_verify($losen, $hash)) { $roll = $r; break; }
            }
            if ($roll === null) {
                sleep(1); // gör det långsamt att gissa
                svara(['fel' => 'Fel lösenord.'], 401);
            }
            session_regenerate_id(true);
            $_SESSION = ['roll' => $roll];
            svara(['ok' => true, 'roll' => $roll]);

        case 'POST logout':
            starta_session();
            $_SESSION = [];
            session_destroy();
            svara(['ok' => true]);

        case 'GET admin':
            krav_tranare();
            $roll = roll();
            $pdo = db();
            $instruktorer = [];
            $antal = [];
            // Fyra veckor från första kommande pass, så att passen efter terminsstart går att bemanna i förväg.
            $forsta = kommande_pass(400);
            $pass = kommande_pass(28, $forsta ? new DateTimeImmutable($forsta[0]['datum']) : null);
            foreach ($pass as $p) foreach ($p['ledare'] as $l) $antal[$l['id']] = ($antal[$l['id']] ?? 0) + 1;
            foreach ($pdo->query('SELECT * FROM instruktor ORDER BY namn') as $i) {
                $instruktorer[] = ['id' => (int)$i['id'], 'namn' => $i['namn'], 'epost' => $i['epost'],
                    'antal' => $antal[(int)$i['id']] ?? 0];
            }
            $anmalningar = $pdo->query('SELECT * FROM anmalan ORDER BY id DESC')->fetchAll();
            foreach ($anmalningar as &$a) { $a['id'] = (int)$a['id']; $a['klar'] = (bool)$a['klar']; $a['ingen_bild'] = (bool)$a['ingen_bild']; }
            $mallar = $pdo->query('SELECT * FROM pass_mall ORDER BY veckodag, tid')->fetchAll();
            foreach ($mallar as &$m) { $m['id'] = (int)$m['id']; $m['veckodag'] = (int)$m['veckodag']; }
            // Personnummer skickas aldrig hela till adminsidan; de finns bara i Excel-filen.
            $overgangar = [];
            foreach ($pdo->query('SELECT * FROM overgang ORDER BY id DESC') as $o) {
                $overgangar[] = ['id' => (int)$o['id'], 'skapad' => $o['skapad'], 'namn' => $o['namn'],
                    'personnummer' => dolt_personnummer($o['personnummer']), 'fodelsear' => substr($o['personnummer'], 0, 4),
                    'grupp' => $o['grupp'], 'malsman' => $o['malsman'], 'epost' => $o['epost'], 'epost_fler' => $o['epost_fler'],
                    'mobil' => $o['mobil'], 'kommentar' => $o['kommentar'], 'klar' => (bool)$o['klar'], 'ingen_bild' => (bool)$o['ingen_bild']];
            }
            if ($roll === 'tranare') {
                // Tränare ser bara det som behövs på fliken Pass: inga anmälningar, registreringar eller e-postadresser.
                $instruktorer = array_map(fn($i) => ['id' => $i['id'], 'namn' => $i['namn'], 'antal' => $i['antal']], $instruktorer);
                $anmalningar = [];
                $overgangar = [];
            }
            svara(['roll' => $roll, 'pass' => $pass, 'mallar' => $mallar, 'instruktorer' => $instruktorer, 'anmalningar' => $anmalningar, 'overgangar' => $overgangar]);

        case 'POST overgang_klar':
            krav_admin();
            db()->prepare('UPDATE overgang SET klar = ? WHERE id = ?')->execute([empty($in['klar']) ? 0 : 1, (int)($in['id'] ?? 0)]);
            svara(['ok' => true]);

        case 'POST ta_bort_overgang':
            krav_admin();
            db()->prepare('DELETE FROM overgang WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
            svara(['ok' => true]);

        case 'GET excel_overgang':
            krav_admin();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="registreringar-' . date('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            $ut = fopen('php://output', 'w');
            fwrite($ut, "\xEF\xBB\xBF");
            fputcsv($ut, ['Typ', 'Datum', 'Namn', 'Personnummer', 'Födelseår', 'Målsman', 'E-post', 'Fler e-post', 'Mobil', 'Grupp (tidiga registreringar)', 'Kommentar', 'Klar'], ';');
            foreach (db()->query('SELECT * FROM overgang ORDER BY id') as $o) {
                $p = $o['personnummer'];
                fputcsv($ut, ['Befintlig medlem', $o['skapad'], skydda_excel($o['namn']), substr($p, 0, 8) . '-' . substr($p, 8), substr($p, 0, 4),
                    skydda_excel((string)$o['malsman']), $o['epost'], (string)$o['epost_fler'], skydda_excel((string)$o['mobil']),
                    skydda_excel($o['grupp']), skydda_excel((string)$o['kommentar']), $o['klar'] ? 'Ja' : 'Nej'], ';');
            }
            exit;

        case 'POST stall_in':
            krav_tranare();
            $p = hitta_pass((string)($in['pass'] ?? ''));
            $orsak = trim((string)($in['orsak'] ?? ''));
            if (mb_strlen($orsak) > 200) svara(['fel' => 'Orsaken får vara högst 200 tecken.'], 400);
            $pdo = db();
            $pdo->prepare('DELETE FROM pass_installt WHERE pass = ?')->execute([$p['id']]);
            if (!empty($in['installt'])) $pdo->prepare('INSERT INTO pass_installt (pass, orsak) VALUES (?, ?)')->execute([$p['id'], $orsak ?: null]);
            svara(['ok' => true]);

        case 'POST spara_mall':
            // Lägg till eller ändra ett återkommande pass eller ett enstaka extrapass.
            krav_tranare();
            $m = las_mall($in);
            $pdo = db();
            if (!empty($in['id'])) {
                $pdo->prepare('UPDATE pass_mall SET veckodag = ?, tid = ?, grupp = ?, kategori = ?, fran = ?, till = ? WHERE id = ?')
                    ->execute([$m['veckodag'], $m['tid'], $m['grupp'], $m['kategori'], $m['fran'], $m['till'], (int)$in['id']]);
            } else {
                $pdo->prepare('INSERT INTO pass_mall (veckodag, tid, grupp, kategori, fran, till) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$m['veckodag'], $m['tid'], $m['grupp'], $m['kategori'], $m['fran'], $m['till']]);
            }
            svara(['ok' => true]);

        case 'POST ta_bort_mall':
            krav_tranare();
            ta_bort_mall((int)($in['id'] ?? 0));
            svara(['ok' => true]);

        case 'GET statistik':
            krav_admin();
            [$fran, $till] = period();
            svara(['fran' => $fran, 'till' => $till, 'instruktorer' => instruktor_historik($fran, $till)]);

        case 'GET excel_instruktorer':
            krav_admin();
            [$fran, $till] = period();
            $hist = instruktor_historik($fran, $till);
            $manader = [];
            for ($d = new DateTimeImmutable(substr($fran, 0, 7) . '-01'); $d->format('Y-m') <= substr($till, 0, 7); $d = $d->modify('+1 month')) $manader[] = $d->format('Y-m');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="instruktorer-' . $fran . '-till-' . $till . '.csv"');
            header('Cache-Control: no-store');
            $ut = fopen('php://output', 'w');
            fwrite($ut, "\xEF\xBB\xBF");
            fputcsv($ut, ["Pass per instruktör $fran till $till (inställda pass räknas inte)"], ';');
            fputcsv($ut, array_merge(['Instruktör', 'Totalt'], $manader), ';');
            foreach ($hist as $i) {
                $per = array_fill_keys($manader, 0);
                foreach ($i['pass'] as $p) $per[substr($p['datum'], 0, 7)]++;
                fputcsv($ut, array_merge([skydda_excel($i['namn']), $i['antal']], array_values($per)), ';');
            }
            fputcsv($ut, [], ';');
            fputcsv($ut, ['Instruktör', 'Datum', 'Tid', 'Grupp'], ';');
            foreach ($hist as $i) foreach ($i['pass'] as $p) fputcsv($ut, [skydda_excel($i['namn']), $p['datum'], $p['tid'], skydda_excel($p['grupp'])], ';');
            exit;

        case 'POST admin_bemanna':
            // Admin sätter en instruktör på ett pass, eller tar bort hen.
            krav_tranare();
            $p = hitta_pass((string)($in['pass'] ?? ''));
            $id = (int)($in['instruktor'] ?? 0);
            $pdo = db();
            $st = $pdo->prepare('SELECT id FROM instruktor WHERE id = ?');
            $st->execute([$id]);
            if (!$st->fetch()) svara(['fel' => 'Instruktören finns inte.'], 404);
            if (!empty($in['kommer']) && $p['installt']) svara(['fel' => 'Passet är inställt.'], 409);
            $pdo->prepare('DELETE FROM bemanning WHERE pass = ? AND instruktor_id = ?')->execute([$p['id'], $id]);
            if (!empty($in['kommer'])) {
                $pdo->prepare('INSERT INTO bemanning (pass, instruktor_id) VALUES (?, ?)')->execute([$p['id'], $id]);
            } else {
                $pdo->prepare('DELETE FROM paminnelse WHERE pass = ?')->execute([$p['id']]);
            }
            svara(['ok' => true]);

        case 'POST ny_instruktor':
            krav_tranare(); // tränare får lägga till och ta bort tränare, men inte ändra
            $namn = trim((string)($in['namn'] ?? ''));
            $epost = trim((string)($in['epost'] ?? ''));
            if ($namn === '' || mb_strlen($namn) > 100) svara(['fel' => 'Skriv ett namn.'], 400);
            if ($epost !== '' && !filter_var($epost, FILTER_VALIDATE_EMAIL)) svara(['fel' => 'E-postadressen ser inte rätt ut.'], 400);
            db()->prepare('INSERT INTO instruktor (namn, epost, kod) VALUES (?, ?, ?)')->execute([$namn, $epost ?: null, ny_kod()]);
            svara(['ok' => true]);

        case 'POST andra_instruktor':
            krav_admin();
            $namn = trim((string)($in['namn'] ?? ''));
            $epost = trim((string)($in['epost'] ?? ''));
            if ($namn === '' || mb_strlen($namn) > 100) svara(['fel' => 'Skriv ett namn.'], 400);
            if ($epost !== '' && !filter_var($epost, FILTER_VALIDATE_EMAIL)) svara(['fel' => 'E-postadressen ser inte rätt ut.'], 400);
            db()->prepare('UPDATE instruktor SET namn = ?, epost = ? WHERE id = ?')->execute([$namn, $epost ?: null, (int)($in['id'] ?? 0)]);
            svara(['ok' => true]);

        case 'POST ta_bort_instruktor':
            krav_tranare();
            $id = (int)($in['id'] ?? 0);
            $pdo = db();
            $pdo->prepare('DELETE FROM bemanning WHERE instruktor_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM instruktor WHERE id = ?')->execute([$id]);
            svara(['ok' => true]);

        case 'POST anmalan_klar':
            krav_admin();
            db()->prepare('UPDATE anmalan SET klar = ? WHERE id = ?')->execute([empty($in['klar']) ? 0 : 1, (int)($in['id'] ?? 0)]);
            svara(['ok' => true]);

        case 'POST ta_bort_anmalan':
            krav_admin();
            db()->prepare('DELETE FROM anmalan WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
            svara(['ok' => true]);

        case 'GET excel':
            krav_admin();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="anmalningar-' . date('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            $ut = fopen('php://output', 'w');
            fwrite($ut, "\xEF\xBB\xBF"); // så att Excel förstår å, ä och ö
            fputcsv($ut, ['Typ', 'Datum', 'Ärende', 'Vem', 'Födelseår', 'Namn', 'E-post', 'Mobil', 'Kommentar', 'Klar'], ';');
            foreach (db()->query('SELECT * FROM anmalan ORDER BY id') as $a) {
                fputcsv($ut, ['Ny', $a['skapad'], ARENDEN[$a['arende']] ?? $a['arende'], vem_text($a['vem']), $a['alder'],
                    skydda_excel($a['namn']), $a['epost'], skydda_excel((string)$a['mobil']), skydda_excel((string)$a['kommentar']), $a['klar'] ? 'Ja' : 'Nej'], ';');
            }
            exit;

        default:
            svara(['fel' => 'Okänd begäran.'], 404);
    }
} catch (Throwable $e) {
    error_log((string)$e);
    svara(['fel' => 'Något gick fel på servern.'], 500);
}

// ---------- hjälpfunktioner ----------
function starta_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('sanshin_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict',
        'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')]);
    session_start();
}

// Vem som är inloggad: 'admin', 'tranare' eller null.
function roll(): ?string {
    starta_session();
    if (!empty($_SESSION['admin'])) return 'admin'; // inloggningar från före tränarrollen
    return $_SESSION['roll'] ?? null;
}

// Allt utom fliken Pass: bara admin.
function krav_admin(): void {
    $r = roll();
    if ($r === null) svara(['fel' => 'Logga in först.'], 401);
    if ($r !== 'admin') svara(['fel' => 'Det här kräver adminlösenordet.'], 403);
}

// Fliken Pass: admin och tränare.
function krav_tranare(): void {
    if (!in_array(roll(), ['admin', 'tranare'], true)) svara(['fel' => 'Logga in först.'], 401);
}

// Period för statistiken: ?fran=ÅÅÅÅ-MM-DD&till=ÅÅÅÅ-MM-DD. Standard är årets början till i dag.
function period(): array {
    $ok = fn($s) => is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4));
    $fran = $_GET['fran'] ?? '';
    $till = $_GET['till'] ?? '';
    if (!$ok($fran)) $fran = date('Y') . '-01-01';
    if (!$ok($till)) $till = date('Y-m-d');
    if ($till < $fran) svara(['fel' => 'Slutdatumet måste vara efter startdatumet.'], 400);
    return [$fran, $till];
}

// Läser och kontrollerar ett pass från adminsidan.
function las_mall(array $in): array {
    $datum = fn($s) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && checkdate((int)substr($s, 5, 2), (int)substr($s, 8, 2), (int)substr($s, 0, 4));
    $start = (string)($in['start'] ?? '');
    $slut = (string)($in['slut'] ?? '');
    if (!preg_match('/^([01]\d|2[0-3])[.:][0-5]\d$/', $start) || !preg_match('/^([01]\d|2[0-3])[.:][0-5]\d$/', $slut)) svara(['fel' => 'Fyll i start- och sluttid.'], 400);
    $start = str_replace(':', '.', $start);
    $slut = str_replace(':', '.', $slut);
    if ($slut <= $start) svara(['fel' => 'Sluttiden måste vara efter starttiden.'], 400);
    $grupp = trim((string)($in['grupp'] ?? ''));
    if ($grupp === '' || mb_strlen($grupp) > 100) svara(['fel' => 'Skriv vilken grupp passet är för.'], 400);
    $kategori = (string)($in['kategori'] ?? '');
    if (!isset(KATEGORIER[$kategori])) svara(['fel' => 'Välj barn, ungdom eller vuxna.'], 400);

    if (!empty($in['extra'])) {
        $dag = (string)($in['datum'] ?? '');
        if (!$datum($dag)) svara(['fel' => 'Välj ett datum.'], 400);
        $veckodag = (int)(new DateTimeImmutable($dag))->format('N');
        $fran = $till = $dag;
    } else {
        $veckodag = (int)($in['veckodag'] ?? 0);
        if ($veckodag < 1 || $veckodag > 7) svara(['fel' => 'Välj veckodag.'], 400);
        $fran = (string)($in['fran'] ?? '') ?: null;
        $till = (string)($in['till'] ?? '') ?: null;
        if (($fran && !$datum($fran)) || ($till && !$datum($till))) svara(['fel' => 'Datumet ser inte rätt ut.'], 400);
        if ($fran && $till && $till <= $fran) svara(['fel' => 'Slutdatumet måste vara efter startdatumet.'], 400);
    }
    return ['veckodag' => $veckodag, 'tid' => $start . '–' . $slut, 'grupp' => $grupp, 'kategori' => $kategori, 'fran' => $fran, 'till' => $till];
}

function vem_text(string $vem): string {
    return implode(', ', array_map(fn($v) => VEM[$v] ?? $v, array_filter(explode(',', $vem))));
}

// Fri kommentar från formulären, högst 1000 tecken.
function las_kommentar(array $in): string {
    $k = trim(str_replace("\r", '', (string)($in['kommentar'] ?? '')));
    if (mb_strlen($k) > 1000) svara(['fel' => 'Kommentaren är för lång (högst 1000 tecken).'], 400);
    return $k;
}

// Hindrar att Excel tolkar en cell som en formel.
function skydda_excel(string $s): string {
    return preg_match('/^[=+\-@]/', $s) ? "'" . $s : $s;
}

// Sparar anmälan och returnerar mejlen som ska skickas: [[till, ämne, text], ...].
function ta_emot_anmalan(array $in): array {
    // Skydd mot skräp: ett dolt fält som bara datorprogram fyller i, och för snabbt ifyllt formulär.
    if (trim((string)($in['webbplats'] ?? '')) !== '' || (int)($in['tid'] ?? 0) < 3000) return [];

    $arende = (string)($in['arende'] ?? '');
    $vem = array_values(array_intersect(array_keys(VEM), (array)($in['vem'] ?? [])));
    $alder = trim((string)($in['alder'] ?? ''));
    $namn = trim((string)($in['namn'] ?? ''));
    $epost = trim((string)($in['epost'] ?? ''));
    $mobil = trim((string)($in['mobil'] ?? ''));

    if (!isset(ARENDEN[$arende])) svara(['fel' => 'Välj vad ni vill göra.'], 400);
    if (!$vem) svara(['fel' => 'Välj vem som ska träna.'], 400);
    if ($namn === '' || mb_strlen($namn) > 100) svara(['fel' => 'Fyll i ditt namn.'], 400);
    if (!filter_var($epost, FILTER_VALIDATE_EMAIL) || strlen($epost) > 200) svara(['fel' => 'Fyll i en giltig e-postadress.'], 400);
    if ($mobil !== '' && !preg_match('/^[0-9 +()\-]{5,40}$/', $mobil)) svara(['fel' => 'Mobilnumret ser inte rätt ut.'], 400);
    // Fältet heter alder av historiska skäl men innehåller barnets födelseår.
    $iar = (int)date('Y');
    if ($alder !== '' && (!preg_match('/^\d{4}$/', $alder) || (int)$alder < $iar - 99 || (int)$alder > $iar)) svara(['fel' => 'Skriv födelseåret med fyra siffror, till exempel 2016.'], 400);
    if (!array_intersect($vem, ['barn', 'ungdom'])) $alder = '';

    $kommentar = las_kommentar($in);
    $ingenBild = empty($in['ingen_bild']) ? 0 : 1;
    db()->prepare('INSERT INTO anmalan (skapad, arende, vem, alder, namn, epost, mobil, klar, ingen_bild, kommentar) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)')
        ->execute([nu(), $arende, implode(',', $vem), $alder ?: null, $namn, $epost, $mobil ?: null, $ingenBild, $kommentar ?: null]);

    $sammanfattning = "Ärende: " . ARENDEN[$arende] . "\n"
        . "Vem ska träna: " . vem_text(implode(',', $vem)) . "\n"
        . ($alder !== '' ? "Barnets födelseår: $alder\n" : '')
        . "Namn: $namn\nE-post: $epost\n"
        . ($mobil !== '' ? "Mobil: $mobil\n" : '')
        . ($kommentar !== '' ? "Kommentar: $kommentar\n" : '');

    $k = konfig();
    return [
        [$k['mejl']['klubben'], 'Ny anmälan: ' . ARENDEN[$arende] . ' – ' . $namn,
            "En ny anmälan har kommit in via sajten.\n\n$sammanfattning\nAlla anmälningar finns på adminsidan:\n"
            . rtrim($k['sajt_url'], '/') . "/admin/\n"],
        // UTKAST: texten till föräldern ska godkännas av klubben.
        [$epost, 'Vi har fått din anmälan – Team Sanshin',
            "Hej $namn!\n\nTack för din anmälan till Team Sanshin. Vi har tagit emot den och hör av oss.\n\n"
            . "Det här skickade du:\n$sammanfattning\n"
            . "Vill du ändra något eller att vi tar bort dina uppgifter? Svara på det här mejlet.\n" . "Vill du inte att bilder där ni syns publiceras? Svara på det här mejlet så noterar vi det.\n\n"
            . "Team Sanshin\nBjörngårdsgatan 15, 118 52 Stockholm\n"],
    ];
}

// Sparar en registrering i Team Sanshin 2027 och returnerar mejlen som ska skickas.
// Ken delar in i grupper, så medlemmen väljer ingen grupp. Personnumret skickas aldrig i mejl.
function ta_emot_overgang(array $in): array {
    if (trim((string)($in['webbplats'] ?? '')) !== '' || (int)($in['tid'] ?? 0) < 3000) return [];

    $namn = trim((string)($in['namn'] ?? ''));
    $pnr = normalisera_personnummer((string)($in['personnummer'] ?? ''));
    $malsman = trim((string)($in['malsman'] ?? ''));
    $epost = trim((string)($in['epost'] ?? ''));
    $mobil = trim((string)($in['mobil'] ?? ''));
    // Fler e-postadresser till kontaktlistan (högst fyra), utan dubbletter.
    $fler = [];
    foreach ((array)($in['epost_fler'] ?? []) as $e) {
        $e = trim((string)$e);
        if ($e === '') continue;
        if (!filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($e) > 200) svara(['fel' => 'En av de extra e-postadresserna ser inte rätt ut.'], 400);
        if (strcasecmp($e, $epost) !== 0 && !in_array(strtolower($e), array_map('strtolower', $fler), true)) $fler[] = $e;
    }
    if (count($fler) > 4) svara(['fel' => 'Högst fem e-postadresser.'], 400);

    if ($namn === '' || mb_strlen($namn) > 100) svara(['fel' => 'Fyll i medlemmens namn.'], 400);
    if ($pnr === null) svara(['fel' => 'Personnumret ser inte rätt ut. Skriv det som ÅÅÅÅMMDD-NNNN.'], 400);
    $alder = alder_fran_personnummer($pnr);
    if ($alder < 18 && ($malsman === '' || mb_strlen($malsman) > 100)) svara(['fel' => 'Fyll i namnet på en förälder eller målsman.'], 400);
    if ($alder >= 18) $malsman = '';
    if (!filter_var($epost, FILTER_VALIDATE_EMAIL) || strlen($epost) > 200) svara(['fel' => 'Fyll i en giltig e-postadress.'], 400);
    if ($mobil !== '' && !preg_match('/^[0-9 +()\-]{5,40}$/', $mobil)) svara(['fel' => 'Mobilnumret ser inte rätt ut.'], 400);
    if (empty($in['godkann'])) svara(['fel' => 'Kryssa i att du har läst hur uppgifterna hanteras.'], 400);

    $kommentar = las_kommentar($in);
    $ingenBild = empty($in['ingen_bild']) ? 0 : 1;
    db()->prepare('INSERT INTO overgang (skapad, namn, personnummer, grupp, malsman, epost, epost_fler, mobil, klar, ingen_bild, kommentar) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)')
        ->execute([nu(), $namn, $pnr, '', $malsman ?: null, $epost, $fler ? implode(', ', $fler) : null, $mobil ?: null, $ingenBild, $kommentar ?: null]);

    $alla = array_merge([$epost], $fler);
    $sammanfattning = "Medlem: $namn (född " . substr($pnr, 0, 4) . ")\n"
        . ($malsman !== '' ? "Förälder/målsman: $malsman\n" : '')
        . 'E-post till kontaktlistan: ' . implode(', ', $alla) . "\n" . ($mobil !== '' ? "Mobil: $mobil\n" : '')
        . ($kommentar !== '' ? "Kommentar: $kommentar\n" : '');
    $k = konfig();
    $mejl = [
        [$k['mejl']['klubben'], 'Ny registrering 2027: ' . $namn,
            "En medlem har registrerat sig för vårterminen 2027 i Team Sanshin.\n\n$sammanfattning\n"
            . "Personnumret finns på adminsidan under Registreringar (i Excel-filen):\n" . rtrim($k['sajt_url'], '/') . "/admin/#overgangar\n"],
    ];
    // Bekräftelse till alla adresser på kontaktlistan. UTKAST: texten ska godkännas av klubben.
    foreach ($alla as $till) {
        $mejl[] = [$till, 'Registreringen är mottagen – Team Sanshin 2027',
            "Hej!\n\nTack! Vi har tagit emot registreringen för vårterminen 2027 i Team Sanshin för $namn.\n\n"
            . "I början av januari skickar vi ut mejl om terminsstart, gruppindelning, terminsavgift och annan information.\n\n"
            . "Det här skickade du (personnumret visas inte i mejlet):\n$sammanfattning\n"
            . "Vill du ändra något eller att vi tar bort uppgifterna? Svara på det här mejlet.\n" . "Vill du inte att bilder där medlemmen syns publiceras? Svara på det här mejlet så noterar vi det.\n\n"
            . "Team Sanshin\nBjörngårdsgatan 15, 118 52 Stockholm\n"];
    }
    return $mejl;
}

// Skickar svaret till webbläsaren direkt och låter skriptet fortsätta (till exempel med mejl) efteråt.
function svara_och_fortsatt(array $data): void {
    ignore_user_abort(true);
    set_time_limit(120);
    $kropp = json_encode($data, JSON_UNESCAPED_UNICODE);
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (function_exists('fastcgi_finish_request')) { // PHP-FPM
        echo $kropp;
        fastcgi_finish_request();
        return;
    }
    // Apache med mod_php: avsluta svaret med känd längd och utan komprimering, och töm bufferten.
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Encoding: identity');
    header('Content-Length: ' . strlen($kropp));
    header('Connection: close');
    echo $kropp;
    flush();
}
