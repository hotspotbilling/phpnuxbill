<?php
/**
 * Standalone tests for CustomerImport (CSV parsing + validation).
 * Run: php tests/customer-import-test.php
 * Exit code 0 = all checks passed, 1 = at least one failure / class missing.
 */

$classFile = __DIR__ . '/../system/autoload/CustomerImport.php';

if (!is_file($classFile)) {
    echo "FAIL: CustomerImport class file missing ({$classFile})\n";
    echo "FAIL 0/1 - class file missing\n";
    exit(1);
}

require_once $classFile;

if (!class_exists('CustomerImport', false)) {
    echo "FAIL: CustomerImport class not defined\n";
    echo "FAIL 0/1 - class not defined\n";
    exit(1);
}

foreach (['normalizeHeader', 'parseCsvText', 'validateRows', 'sampleCsv'] as $method) {
    if (!method_exists('CustomerImport', $method)) {
        echo "FAIL: CustomerImport::{$method}() missing\n";
        echo "FAIL 0/1 - method {$method} missing\n";
        exit(1);
    }
}

$pass = 0;
$failures = [];

function check(string $label, bool $cond): void
{
    global $pass, $failures;
    if ($cond) {
        $pass++;
        echo "ok: {$label}\n";
    } else {
        $failures[] = $label;
        echo "FAIL: {$label}\n";
    }
}

// ---------------------------------------------------------------------------
// 1. normalizeHeader
// ---------------------------------------------------------------------------
check("normalizeHeader ' Phone Number ' => phonenumber", CustomerImport::normalizeHeader(' Phone Number ') === 'phonenumber');
check("normalizeHeader 'Full Name' => fullname", CustomerImport::normalizeHeader('Full Name') === 'fullname');
check("normalizeHeader 'E-mail' => email", CustomerImport::normalizeHeader('E-mail') === 'email');
check("normalizeHeader 'Sub District' => district", CustomerImport::normalizeHeader('Sub District') === 'district');
check("normalizeHeader 'Balance' => null", CustomerImport::normalizeHeader('Balance') === null);
check("normalizeHeader 'ID' => null", CustomerImport::normalizeHeader('ID') === null);
check("normalizeHeader 'UNKNOWNXYZ' => null", CustomerImport::normalizeHeader('UNKNOWNXYZ') === null);
check("normalizeHeader BOM 'Username' => username", CustomerImport::normalizeHeader("\xEF\xBB\xBFUsername") === 'username');
check("normalizeHeader 'Service Type' => service_type", CustomerImport::normalizeHeader('Service Type') === 'service_type');
check("normalizeHeader 'service_type' => service_type", CustomerImport::normalizeHeader('service_type') === 'service_type');

// ---------------------------------------------------------------------------
// 2. parseCsvText with BOM + semicolon delimiter
// ---------------------------------------------------------------------------
$parsed2 = CustomerImport::parseCsvText("\xEF\xBB\xBFusername;fullname;phone;balance\ntaken;Taken User;0917;100\n");
check("BOM/semicolon parse: 1 row", count($parsed2['rows'] ?? []) === 1);
check("BOM/semicolon parse: username 'taken'", ($parsed2['rows'][0]['username'] ?? null) === 'taken');
check("BOM/semicolon parse: phonenumber '0917'", ($parsed2['rows'][0]['phonenumber'] ?? null) === '0917');
check("BOM/semicolon parse: no 'balance' key", !array_key_exists('balance', $parsed2['rows'][0] ?? []));
check("BOM/semicolon parse: columns map", ($parsed2['columns'] ?? null) === [0 => 'username', 1 => 'fullname', 2 => 'phonenumber']);
check("BOM/semicolon parse: _row === 2", ($parsed2['rows'][0]['_row'] ?? null) === 2);

// ---------------------------------------------------------------------------
// 3. parseCsvText missing fullname column throws InvalidArgumentException
// ---------------------------------------------------------------------------
$threw = false;
$threwNamesColumn = false;
try {
    CustomerImport::parseCsvText("username;phone\nabc;0917\n");
} catch (InvalidArgumentException $e) {
    $threw = true;
    $threwNamesColumn = stripos($e->getMessage(), 'fullname') !== false;
} catch (Throwable $e) {
    $threw = false;
}
check("missing fullname column throws InvalidArgumentException", $threw);
check("missing fullname exception names the column", $threwNamesColumn);

// ---------------------------------------------------------------------------
// 4. Quoted comma in address + a blank line: correct _row numbers
// ---------------------------------------------------------------------------
$csv4 = "username,fullname,address\n"
    . "alice,\"Alice A\",\"Brgy. Poblacion, Cuartero\"\n"
    . "\n"
    . "bob,Bob B,Somewhere\n";
$parsed4 = CustomerImport::parseCsvText($csv4);
check("quoted comma + blank: 2 data rows", count($parsed4['rows'] ?? []) === 2);
check("quoted comma + blank: first row _row === 2", ($parsed4['rows'][0]['_row'] ?? null) === 2);
check("quoted comma + blank: second row _row === 4", ($parsed4['rows'][1]['_row'] ?? null) === 4);
check("quoted comma: address kept intact", ($parsed4['rows'][0]['address'] ?? null) === 'Brgy. Poblacion, Cuartero');
check("quoted comma + blank: second username 'bob'", ($parsed4['rows'][1]['username'] ?? null) === 'bob');

// Extra parse checks aligned with the brief: tab delimiter, trailing cells,
// duplicate mapped header (first column wins).
$parsedTab = CustomerImport::parseCsvText("username\tfullname\tphone\ncarol\tCarol C\t0918\n");
check("tab delimiter parse: phonenumber '0918'", ($parsedTab['rows'][0]['phonenumber'] ?? null) === '0918');

$parsedShort = CustomerImport::parseCsvText("username,fullname,phone\ndave,Dave D\n");
check("missing trailing cell becomes ''", ($parsedShort['rows'][0]['phonenumber'] ?? null) === '');

$parsedDupHeader = CustomerImport::parseCsvText("username,fullname,phone,phone\nerin,Erin E,1111,2222\n");
check("duplicate header maps first column only", ($parsedDupHeader['columns'] ?? null) === [0 => 'username', 1 => 'fullname', 2 => 'phonenumber']);
check("duplicate header: first phone value wins", ($parsedDupHeader['rows'][0]['phonenumber'] ?? null) === '1111');

// Leading blank records before the header are skipped (Excel/Sheets exports
// often start with blank rows); _row stays spreadsheet-accurate, i.e. the
// actual record position: two leading blanks -> header is record 3, first
// data record is _row 4, blank after alice -> bob is _row 6.
$parsedLeading = ['columns' => [], 'rows' => []];
try {
    $parsedLeading = CustomerImport::parseCsvText("\n\nusername,fullname,phone\nalice,Alice A,0917\n\nbob,Bob B,0918\n");
} catch (Throwable $e) {
    $parsedLeading = ['columns' => [], 'rows' => []];
}
check("leading blanks: 2 data rows parsed", count($parsedLeading['rows'] ?? []) === 2);
check("leading blanks: columns mapped", ($parsedLeading['columns'] ?? null) === [0 => 'username', 1 => 'fullname', 2 => 'phonenumber']);
check("leading blanks: first data row _row === 4", ($parsedLeading['rows'][0]['_row'] ?? null) === 4);
check("leading blanks: first username 'alice'", ($parsedLeading['rows'][0]['username'] ?? null) === 'alice');
check("leading blanks: first phonenumber '0917'", ($parsedLeading['rows'][0]['phonenumber'] ?? null) === '0917');
check("leading blanks: second data row _row === 6", ($parsedLeading['rows'][1]['_row'] ?? null) === 6);

$parsedLeadingSemi = ['columns' => [], 'rows' => []];
try {
    $parsedLeadingSemi = CustomerImport::parseCsvText("\nusername;fullname;phone\ncarol;Carol C;0919\n");
} catch (Throwable $e) {
    $parsedLeadingSemi = ['columns' => [], 'rows' => []];
}
check("leading blank + semicolon: username 'carol'", ($parsedLeadingSemi['rows'][0]['username'] ?? null) === 'carol');
check("leading blank + semicolon: first data row _row === 3", ($parsedLeadingSemi['rows'][0]['_row'] ?? null) === 3);

// ---------------------------------------------------------------------------
// 5. validateRows matrix
// ---------------------------------------------------------------------------
$exists = function (string $u): bool {
    return in_array($u, ['taken'], true);
};
$genPassword = function (): string {
    return 'GenPass99';
};

$rows5 = [
    ['_row' => 2, 'username' => 'alice', 'fullname' => 'Alice A'],
    ['_row' => 3, 'username' => 'taken', 'fullname' => 'Taken User'],
    ['_row' => 4, 'username' => 'alice', 'fullname' => 'Alice Again'],
    ['_row' => 5, 'username' => 'ab', 'fullname' => 'Valid Name'],
    ['_row' => 6, 'username' => 'carol', 'fullname' => ''],
    ['_row' => 7, 'username' => 'dave', 'fullname' => 'Dave D', 'password' => 'pw'],
    ['_row' => 8, 'username' => 'erin', 'fullname' => 'Erin E', 'password' => 'goodpass1', 'service_type' => 'hotspot', 'account_type' => 'business'],
];

$result5 = CustomerImport::validateRows($rows5, $exists, $genPassword);
$valid5 = $result5['valid'] ?? [];
$skipped5 = $result5['skipped'] ?? [];

check("validateRows matrix: valid count 2", count($valid5) === 2);
check("validateRows matrix: skipped count 5", count($skipped5) === 5);

// Index skipped entries by row for assertions.
$skippedByRow = [];
foreach ($skipped5 as $entry) {
    $skippedByRow[$entry['row'] ?? -1] = $entry;
}

// row2 alice -> valid, generated
$v0 = $valid5[0] ?? [];
check("row2 alice: valid row === 2", ($v0['row'] ?? null) === 2);
check("row2 alice: generated === true", ($v0['generated'] ?? null) === true);
check("row2 alice: password 'GenPass99'", ($v0['data']['password'] ?? null) === 'GenPass99');
check("row2 alice: username 'alice'", ($v0['data']['username'] ?? null) === 'alice');
check("row2 alice: fullname 'Alice A'", ($v0['data']['fullname'] ?? null) === 'Alice A');
check("row2 alice: service_type 'Others'", ($v0['data']['service_type'] ?? null) === 'Others');
check("row2 alice: account_type 'Personal'", ($v0['data']['account_type'] ?? null) === 'Personal');

$expectedDataKeys = ['username', 'fullname', 'password', 'email', 'phonenumber', 'address', 'city', 'district', 'state', 'zip', 'coordinates', 'pppoe_username', 'pppoe_password', 'pppoe_ip', 'service_type', 'account_type'];
$allKeysPresent = true;
foreach ($expectedDataKeys as $k) {
    if (!array_key_exists($k, $v0['data'] ?? [])) {
        $allKeysPresent = false;
        break;
    }
}
check("row2 alice: data has all default keys", $allKeysPresent);
check("row2 alice: unset optional fields default to ''", ($v0['data']['email'] ?? null) === '' && ($v0['data']['phonenumber'] ?? null) === '' && ($v0['data']['zip'] ?? null) === '');

// row3 taken -> duplicate (exists in DB)
check("row3 taken: skipped duplicate", ($skippedByRow[3]['reason'] ?? null) === 'duplicate');
check("row3 taken: message 'Account already exists'", ($skippedByRow[3]['message'] ?? null) === 'Account already exists');
check("row3 taken: username 'taken'", ($skippedByRow[3]['username'] ?? null) === 'taken');

// row4 alice again -> duplicate (in-file)
check("row4 alice again: skipped duplicate", ($skippedByRow[4]['reason'] ?? null) === 'duplicate');
check("row4 alice again: message 'Account already exists'", ($skippedByRow[4]['message'] ?? null) === 'Account already exists');

// row5 username 'ab' -> invalid (username)
check("row5 ab: skipped invalid", ($skippedByRow[5]['reason'] ?? null) === 'invalid');
check("row5 ab: message mentions username length", str_contains($skippedByRow[5]['message'] ?? '', 'Username should be between 3 to 45 characters'));

// row6 fullname '' -> invalid (fullname)
check("row6 empty fullname: skipped invalid", ($skippedByRow[6]['reason'] ?? null) === 'invalid');
check("row6 empty fullname: message mentions fullname length", str_contains($skippedByRow[6]['message'] ?? '', 'Full Name should be between 2 to 35 characters'));

// row7 password 'pw' -> invalid (password)
check("row7 short password: skipped invalid", ($skippedByRow[7]['reason'] ?? null) === 'invalid');
check("row7 short password: message mentions password length", str_contains($skippedByRow[7]['message'] ?? '', 'Password should be between 3 to 35 characters'));

// row8 erin -> valid Hotspot/Business, generated=false
$v1 = $valid5[1] ?? [];
check("row8 erin: valid row === 8", ($v1['row'] ?? null) === 8);
check("row8 erin: generated === false", ($v1['generated'] ?? null) === false);
check("row8 erin: password 'goodpass1'", ($v1['data']['password'] ?? null) === 'goodpass1');
check("row8 erin: service_type 'Hotspot'", ($v1['data']['service_type'] ?? null) === 'Hotspot');
check("row8 erin: account_type 'Business'", ($v1['data']['account_type'] ?? null) === 'Business');

// Extra: invalid rows do NOT claim their username for dedup.
$resultInvalidClaim = CustomerImport::validateRows(
    [
        ['_row' => 2, 'username' => 'frank', 'fullname' => ''],
        ['_row' => 3, 'username' => 'frank', 'fullname' => 'Frank F'],
    ],
    function (string $u): bool {
        return false;
    },
    $genPassword
);
check("invalid row does not claim username: later same username valid", count($resultInvalidClaim['valid'] ?? []) === 1 && ($resultInvalidClaim['valid'][0]['data']['username'] ?? null) === 'frank');

// Extra: service_type 'pppoe' maps to 'PPPoE'.
$resultPppoe = CustomerImport::validateRows(
    [
        ['_row' => 2, 'username' => 'gina', 'fullname' => 'Gina G', 'password' => 'goodpass1', 'service_type' => 'PPPOE'],
    ],
    function (string $u): bool {
        return false;
    },
    $genPassword
);
check("service_type 'PPPOE' => 'PPPoE'", ($resultPppoe['valid'][0]['data']['service_type'] ?? null) === 'PPPoE');

// Extra: username sanitization strips disallowed characters.
$resultSanitize = CustomerImport::validateRows(
    [
        ['_row' => 2, 'username' => ' h a n k! ', 'fullname' => 'Hank H', 'password' => 'goodpass1'],
    ],
    function (string $u): bool {
        return false;
    },
    $genPassword
);
check("username sanitized ' hank! ' => 'hank'", ($resultSanitize['valid'][0]['data']['username'] ?? null) === 'hank');

// Extra: username length capped at the varchar(45) schema limit (45 valid, 46 invalid).
$neverExists = function (string $u): bool {
    return false;
};
$result45 = CustomerImport::validateRows(
    [
        ['_row' => 2, 'username' => str_repeat('u', 45), 'fullname' => 'Long User', 'password' => 'goodpass1'],
    ],
    $neverExists,
    $genPassword
);
check("username 45 chars: valid (varchar(45) cap)", count($result45['valid'] ?? []) === 1 && ($result45['valid'][0]['data']['username'] ?? null) === str_repeat('u', 45));
$result46 = CustomerImport::validateRows(
    [
        ['_row' => 2, 'username' => str_repeat('u', 46), 'fullname' => 'Long User', 'password' => 'goodpass1'],
    ],
    $neverExists,
    $genPassword
);
check("username 46 chars: skipped invalid (varchar(45) cap)", count($result46['valid'] ?? []) === 0 && ($result46['skipped'][0]['reason'] ?? null) === 'invalid' && str_contains($result46['skipped'][0]['message'] ?? '', 'Username should be between 3 to 45 characters'));

// ---------------------------------------------------------------------------
// 6. sampleCsv() round-trip
// ---------------------------------------------------------------------------
$sample = CustomerImport::sampleCsv();
$sampleFirstLine = rtrim(explode("\n", $sample)[0] ?? '', "\r");
check(
    "sampleCsv header row exact",
    $sampleFirstLine === 'username,fullname,password,email,phonenumber,address,city,district,state,zip,service_type,account_type,coordinates'
);
check("sampleCsv address is quoted (contains comma)", str_contains($sample, '"Brgy. Poblacion, Cuartero, Capiz"'));

$parsedSample = CustomerImport::parseCsvText($sample);
check("sampleCsv round-trip: 1 row", count($parsedSample['rows'] ?? []) === 1);
check("sampleCsv round-trip: username 'juan.delacruz'", ($parsedSample['rows'][0]['username'] ?? null) === 'juan.delacruz');
check("sampleCsv round-trip: address intact", ($parsedSample['rows'][0]['address'] ?? null) === 'Brgy. Poblacion, Cuartero, Capiz');

$resultSample = CustomerImport::validateRows(
    $parsedSample['rows'] ?? [],
    function (string $u): bool {
        return false;
    },
    $genPassword
);
check("sampleCsv validate: 1 valid", count($resultSample['valid'] ?? []) === 1);
check("sampleCsv validate: service_type 'Hotspot'", ($resultSample['valid'][0]['data']['service_type'] ?? null) === 'Hotspot');
check("sampleCsv validate: account_type 'Personal'", ($resultSample['valid'][0]['data']['account_type'] ?? null) === 'Personal');
check("sampleCsv validate: empty password generated", ($resultSample['valid'][0]['generated'] ?? null) === true && ($resultSample['valid'][0]['data']['password'] ?? null) === 'GenPass99');

// ---------------------------------------------------------------------------
// 7. Dedup short-circuit: the in-file claimed set is checked BEFORE calling
//    $exists, so repeated in-file duplicates cost no DB lookup; and
//    $genPassword is never called for invalid or duplicate rows.
// ---------------------------------------------------------------------------
$existsCallsForXavier = 0;
$resultDedup = CustomerImport::validateRows(
    [
        ['_row' => 2, 'username' => 'xavier', 'fullname' => 'Xavier X', 'password' => 'goodpass1'],
        ['_row' => 3, 'username' => 'xavier', 'fullname' => 'Xavier Again', 'password' => 'goodpass1'],
    ],
    function (string $u) use (&$existsCallsForXavier): bool {
        if ($u === 'xavier') {
            $existsCallsForXavier++;
        }
        return false;
    },
    function (): string {
        return 'GenPass99';
    }
);
check("dedup short-circuit: \$exists called exactly once for 'xavier'", $existsCallsForXavier === 1);
check("dedup short-circuit: 1 valid + 1 duplicate skipped", count($resultDedup['valid'] ?? []) === 1 && count($resultDedup['skipped'] ?? []) === 1 && ($resultDedup['skipped'][0]['reason'] ?? null) === 'duplicate');

$genCallsDedup = 0;
$resultNoGen = CustomerImport::validateRows(
    [
        ['_row' => 2, 'username' => 'taken', 'fullname' => 'Taken User'],
        ['_row' => 3, 'username' => 'validuser', 'fullname' => 'Valid User', 'password' => 'goodpass1'],
        ['_row' => 4, 'username' => 'validuser', 'fullname' => 'Valid Again'],
        ['_row' => 5, 'username' => 'ab', 'fullname' => 'Short Name'],
        ['_row' => 6, 'username' => 'carol2', 'fullname' => ''],
    ],
    function (string $u): bool {
        return $u === 'taken';
    },
    function () use (&$genCallsDedup): string {
        $genCallsDedup++;
        return 'GenPass99';
    }
);
check("genPassword never called for invalid/duplicate rows", $genCallsDedup === 0);
check("genPassword scenario: 1 valid + 4 skipped", count($resultNoGen['valid'] ?? []) === 1 && count($resultNoGen['skipped'] ?? []) === 4);

// ---------------------------------------------------------------------------
// 8. parseXlsxFile with a minimal XLSX fixture built at runtime.
//    Row 1 empty; row 2 header (shared strings); row 3 alice (shared +
//    numeric phone/balance); row 4 bob (inlineStr, numeric balance 5.5);
//    row 5 empty; row 6 carol (shared, phone cell absent).
// ---------------------------------------------------------------------------
$xlsxPath = tempnam(sys_get_temp_dir(), 'custimport_');
$xlsxParsed = ['columns' => [], 'rows' => []];
if ($xlsxPath !== false && class_exists('ZipArchive')) {
    unlink($xlsxPath);
    $zipFixture = new ZipArchive();
    if ($zipFixture->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $zipFixture->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
        $zipFixture->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zipFixture->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zipFixture->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zipFixture->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="8" uniqueCount="8"><si><t>username</t></si><si><t>Full Name</t></si><si><t>phone</t></si><si><t>balance</t></si><si><t>alice</t></si><si><t>Alice A</t></si><si><t>carol</t></si><si><t>Carol C</t></si></sst>');
        $zipFixture->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheetData>'
            . '<row r="1"></row>'
            . '<row r="2"><c r="A2" t="s"><v>0</v></c><c r="B2" t="s"><v>1</v></c><c r="C2" t="s"><v>2</v></c><c r="D2" t="s"><v>3</v></c></row>'
            . '<row r="3"><c r="A3" t="s"><v>4</v></c><c r="B3" t="s"><v>5</v></c><c r="C3"><v>917</v></c><c r="D3"><v>100</v></c></row>'
            . '<row r="4"><c r="A4" t="inlineStr"><is><t>bob</t></is></c><c r="B4" t="inlineStr"><is><t>Bob B</t></is></c><c r="C4" t="inlineStr"><is><t>0918</t></is></c><c r="D4"><v>5.5</v></c></row>'
            . '<row r="5"></row>'
            . '<row r="6"><c r="A6" t="s"><v>6</v></c><c r="B6" t="s"><v>7</v></c></row>'
            . '</sheetData></worksheet>');
        $zipFixture->close();
        try {
            $xlsxParsed = CustomerImport::parseXlsxFile($xlsxPath);
        } catch (Throwable $e) {
            $xlsxParsed = ['columns' => [], 'rows' => []];
        }
    }
}
$xlsxRows = $xlsxParsed['rows'] ?? [];
check("xlsx parse: columns map (balance ignored)", ($xlsxParsed['columns'] ?? null) === [0 => 'username', 1 => 'fullname', 2 => 'phonenumber']);
check("xlsx parse: 3 data rows", count($xlsxRows) === 3);
check("xlsx parse: alice username", ($xlsxRows[0]['username'] ?? null) === 'alice');
check("xlsx parse: alice fullname 'Alice A'", ($xlsxRows[0]['fullname'] ?? null) === 'Alice A');
check("xlsx parse: alice _row === 3", ($xlsxRows[0]['_row'] ?? null) === 3);
check("xlsx parse: alice phonenumber '917' (numeric cell)", ($xlsxRows[0]['phonenumber'] ?? null) === '917');
check("xlsx parse: bob username (inlineStr)", ($xlsxRows[1]['username'] ?? null) === 'bob');
check("xlsx parse: bob _row === 4", ($xlsxRows[1]['_row'] ?? null) === 4);
check("xlsx parse: bob phonenumber '0918' (inlineStr keeps leading zero)", ($xlsxRows[1]['phonenumber'] ?? null) === '0918');
check("xlsx parse: carol username", ($xlsxRows[2]['username'] ?? null) === 'carol');
check("xlsx parse: carol _row === 6 (empty row 5 skipped)", ($xlsxRows[2]['_row'] ?? null) === 6);
check("xlsx parse: carol phonenumber '' (absent cell)", ($xlsxRows[2]['phonenumber'] ?? null) === '');

$resultXlsx = CustomerImport::validateRows(
    $xlsxRows,
    function (string $u): bool {
        return false;
    },
    $genPassword
);
check("xlsx validateRows: 3 valid", count($resultXlsx['valid'] ?? []) === 3);

if ($xlsxPath !== false && is_file($xlsxPath)) {
    unlink($xlsxPath);
}

$badXlsxPath = tempnam(sys_get_temp_dir(), 'custimport_bad_');
$badThrew = false;
$badMessage = '';
if ($badXlsxPath !== false) {
    file_put_contents($badXlsxPath, "not a zip archive");
    try {
        CustomerImport::parseXlsxFile($badXlsxPath);
    } catch (InvalidArgumentException $e) {
        $badThrew = true;
        $badMessage = $e->getMessage();
    } catch (Throwable $e) {
        $badThrew = false;
    }
    unlink($badXlsxPath);
}
check("non-zip XLSX throws InvalidArgumentException", $badThrew);
check("non-zip XLSX exception mentions XLSX", stripos($badMessage, 'xlsx') !== false);

// ---------------------------------------------------------------------------
// 9. Fix round 1: (a) rows without a row r attribute take their row number
//    from the first parseable cell ref (header A3.., alice A4.., bob A6..,
//    carol A7..); (b) t="str" cells are verbatim ('0917'), while no-t
//    numeric cells still normalize (917 -> '917', 5.5 -> '5.5').
// ---------------------------------------------------------------------------
$fixPath = tempnam(sys_get_temp_dir(), 'custimport_fix_');
$fixParsed = ['columns' => [], 'rows' => []];
if ($fixPath !== false && class_exists('ZipArchive')) {
    unlink($fixPath);
    $zipFix = new ZipArchive();
    if ($zipFix->open($fixPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $zipFix->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zipFix->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zipFix->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheetData>'
            . '<row><c r="A3" t="inlineStr"><is><t>username</t></is></c><c r="B3" t="inlineStr"><is><t>fullname</t></is></c><c r="C3" t="inlineStr"><is><t>phone</t></is></c></row>'
            . '<row><c r="A4" t="inlineStr"><is><t>alice</t></is></c><c r="B4" t="inlineStr"><is><t>Alice A</t></is></c><c r="C4"><v>917</v></c></row>'
            . '<row><c r="A6" t="inlineStr"><is><t>bob</t></is></c><c r="B6" t="inlineStr"><is><t>Bob B</t></is></c><c r="C6"><v>5.5</v></c></row>'
            . '<row><c r="A7" t="inlineStr"><is><t>carol</t></is></c><c r="B7" t="inlineStr"><is><t>Carol C</t></is></c><c r="C7" t="str"><v>0917</v></c></row>'
            . '</sheetData></worksheet>');
        $zipFix->close();
        try {
            $fixParsed = CustomerImport::parseXlsxFile($fixPath);
        } catch (Throwable $e) {
            $fixParsed = ['columns' => [], 'rows' => []];
        }
    }
}
$fixRows = $fixParsed['rows'] ?? [];
check("fix round 1: columns map", ($fixParsed['columns'] ?? null) === [0 => 'username', 1 => 'fullname', 2 => 'phonenumber']);
check("fix round 1: 3 data rows", count($fixRows) === 3);
check("fix round 1: alice username", ($fixRows[0]['username'] ?? null) === 'alice');
check("fix round 1: alice _row === 4 from cell ref A4 (no row r)", ($fixRows[0]['_row'] ?? null) === 4);
check("fix round 1: alice phonenumber '917' (no-t numeric still normalized)", ($fixRows[0]['phonenumber'] ?? null) === '917');
check("fix round 1: bob _row === 6 from cell ref A6 (no row r)", ($fixRows[1]['_row'] ?? null) === 6);
check("fix round 1: bob phonenumber '5.5' (no-t numeric still normalized)", ($fixRows[1]['phonenumber'] ?? null) === '5.5');
check("fix round 1: carol _row === 7 from cell ref A7 (no row r)", ($fixRows[2]['_row'] ?? null) === 7);
check("fix round 1: carol phonenumber '0917' verbatim (t=str)", ($fixRows[2]['phonenumber'] ?? null) === '0917');

if ($fixPath !== false && is_file($fixPath)) {
    unlink($fixPath);
}

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------
$total = $pass + count($failures);
if ($failures === []) {
    echo "PASS {$pass}/{$total}\n";
    exit(0);
}

echo "FAIL {$pass}/{$total} passed\n";
foreach ($failures as $failure) {
    echo "  failed: {$failure}\n";
}
exit(1);
