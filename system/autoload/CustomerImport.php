<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * Pure CSV/XLSX parsing and row validation for customer bulk import.
 *
 * No database or device access: duplicate checks and password generation
 * are injected into validateRows() by the caller.
 */
class CustomerImport
{
    /**
     * Map a raw header cell to a canonical customer field name.
     *
     * The cell is trimmed, a leading UTF-8 BOM is stripped, lowercased and
     * stripped of every non-alphanumeric character before lookup, so
     * "Phone Number", "phone_number" and "\xEF\xBB\xBFUsername" all match.
     * Unknown headers (including id, balance and status) return null.
     */
    public static function normalizeHeader(string $h): ?string
    {
        $h = trim($h);
        if (str_starts_with($h, "\xEF\xBB\xBF")) {
            $h = substr($h, 3);
        }
        $h = strtolower($h);
        $h = preg_replace('/[^a-z0-9]/', '', $h) ?? '';

        $map = [
            'username' => 'username',
            'user' => 'username',
            'userid' => 'username',
            'fullname' => 'fullname',
            'name' => 'fullname',
            'customername' => 'fullname',
            'contactname' => 'fullname',
            'password' => 'password',
            'pass' => 'password',
            'pwd' => 'password',
            'email' => 'email',
            'mail' => 'email',
            'emailaddress' => 'email',
            'phonenumber' => 'phonenumber',
            'phone' => 'phonenumber',
            'phoneno' => 'phonenumber',
            'tel' => 'phonenumber',
            'telephone' => 'phonenumber',
            'mobile' => 'phonenumber',
            'mobilephone' => 'phonenumber',
            'contactno' => 'phonenumber',
            'address' => 'address',
            'homeaddress' => 'address',
            'city' => 'city',
            'district' => 'district',
            'subdistrict' => 'district',
            'state' => 'state',
            'province' => 'state',
            'zip' => 'zip',
            'postalcode' => 'zip',
            'zipcode' => 'zip',
            'servicetype' => 'service_type',
            'accounttype' => 'account_type',
            'coordinates' => 'coordinates',
            'coordinate' => 'coordinates',
            'latlong' => 'coordinates',
            'location' => 'coordinates',
            'pppoeusername' => 'pppoe_username',
            'pppoeuser' => 'pppoe_username',
            'pppoepassword' => 'pppoe_password',
            'pppoeip' => 'pppoe_ip',
        ];

        return $map[$h] ?? null;
    }

    /**
     * Parse CSV text into mapped columns and data rows.
     *
     * The delimiter (, ; or tab) is detected from the first non-empty line.
     * Leading all-empty records are skipped (Excel/Sheets exports often
     * start with blank rows); the first non-empty record is the header row.
     * Unknown columns are ignored and, when two columns map to the same
     * field, the first one wins. Blank records are skipped but still count
     * towards `_row`, which is the actual record position (the header is
     * record 1 when there are no leading blank records).
     *
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>}
     * @throws InvalidArgumentException when username or fullname is not mapped.
     */
    public static function parseCsvText(string $text): array
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        $delimiter = self::detectDelimiter($text);

        $fp = fopen('php://temp', 'r+');
        if ($fp === false) {
            throw new RuntimeException('Unable to open temporary stream for CSV parsing');
        }
        fwrite($fp, $text);
        rewind($fp);

        $grid = [];
        $rowNumber = 0;
        while (($record = fgetcsv($fp, null, $delimiter)) !== false) {
            $rowNumber++;
            $cells = [];
            foreach ($record as $idx => $cell) {
                $cells[(int)$idx] = (string)($cell ?? '');
            }
            $grid[$rowNumber] = $cells;
        }
        fclose($fp);

        return self::buildParsed($grid);
    }

    /**
     * Parse an XLSX file into the same shape as parseCsvText().
     *
     * The first worksheet is resolved through xl/workbook.xml and
     * xl/_rels/workbook.xml.rels, falling back to xl/worksheets/sheet1.xml
     * and then to the first xl/worksheets/*.xml entry. Shared strings,
     * inline strings and numeric cells are supported; other cell text
     * comes from the <v> element. XML is matched by local element name,
     * so the spreadsheetml default namespace (and any prefix) works.
     *
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>}
     * @throws InvalidArgumentException when the file cannot be opened as a
     *         zip archive, contains no worksheet, or lacks required columns.
     */
    public static function parseXlsxFile(string $path): array
    {
        if (!class_exists('ZipArchive')) {
            throw new InvalidArgumentException('Unable to read XLSX file: ZipArchive is not available');
        }

        $zip = new ZipArchive();
        if (@$zip->open($path) !== true) {
            throw new InvalidArgumentException('Unable to open XLSX file (not a valid XLSX zip archive)');
        }

        try {
            $worksheetEntry = self::resolveWorksheetEntry($zip);
            if ($worksheetEntry === null) {
                throw new InvalidArgumentException('No worksheet found in XLSX file');
            }
            $sheetXml = $zip->getFromName($worksheetEntry);
            if ($sheetXml === false || trim($sheetXml) === '') {
                throw new InvalidArgumentException('Unable to read worksheet in XLSX file');
            }

            $sharedStrings = [];
            $sharedStringsXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedStringsXml !== false && trim($sharedStringsXml) !== '') {
                $sst = self::loadXmlString($sharedStringsXml);
                if ($sst !== null) {
                    foreach (self::xpathNodes($sst, '/*[local-name()="sst"]/*[local-name()="si"]') as $si) {
                        $sharedStrings[] = self::descendantText($si, 't');
                    }
                }
            }

            $worksheet = self::loadXmlString($sheetXml);
            if ($worksheet === null) {
                throw new InvalidArgumentException('Unable to parse worksheet XML in XLSX file');
            }

            $grid = [];
            $nextRowNumber = 1;
            foreach (self::xpathNodes($worksheet, '/*[local-name()="worksheet"]/*[local-name()="sheetData"]/*[local-name()="row"]') as $rowNode) {
                $cellNodes = self::xpathNodes($rowNode, './*[local-name()="c"]');

                $rowAttrs = $rowNode->attributes();
                $rowRef = isset($rowAttrs['r']) ? trim((string)$rowAttrs['r']) : '';
                if ($rowRef !== '' && is_numeric($rowRef) && (int)$rowRef >= 1) {
                    $rowNumber = (int)$rowRef;
                } else {
                    // No usable row r: derive the row number from the
                    // first parseable cell ref in this row, if any.
                    $rowNumber = null;
                    foreach ($cellNodes as $cellNodeForRef) {
                        $refAttrs = $cellNodeForRef->attributes();
                        $derived = self::rowNumberFromCellRef(isset($refAttrs['r']) ? (string)$refAttrs['r'] : '');
                        if ($derived !== null) {
                            $rowNumber = $derived;
                            break;
                        }
                    }
                    if ($rowNumber === null) {
                        $rowNumber = $nextRowNumber;
                    }
                }
                $nextRowNumber = $rowNumber + 1;

                $cells = $grid[$rowNumber] ?? [];
                $nextCol = 0;
                foreach ($cellNodes as $cellNode) {
                    $cellAttrs = $cellNode->attributes();
                    $col = self::columnIndexFromRef(isset($cellAttrs['r']) ? (string)$cellAttrs['r'] : '');
                    if ($col === null) {
                        $col = $nextCol;
                    }
                    $nextCol = $col + 1;
                    $cells[$col] = self::xlsxCellValue(
                        $cellNode,
                        isset($cellAttrs['t']) ? (string)$cellAttrs['t'] : '',
                        $sharedStrings
                    );
                }
                $grid[$rowNumber] = $cells;
            }
            ksort($grid);

            return self::buildParsed($grid);
        } finally {
            $zip->close();
        }
    }

    /**
     * Validate parsed rows for import.
     *
     * Usernames are sanitized, lengths checked, and the first occurrence of
     * a username wins: usernames of valid and duplicate rows are claimed,
     * usernames of invalid rows are not.
     *
     * @param array<int, array<string, mixed>> $rows Rows as produced by parseCsvText() or parseXlsxFile().
     * @param callable(string): bool $exists Reports whether a username already exists.
     * @param callable(): string $genPassword Generates a password for rows without one.
     * @return array{valid: array<int, array{row: int, data: array<string, string>, generated: bool}>,
     *               skipped: array<int, array{row: int, username: string, reason: string, message: string}>}
     */
    public static function validateRows(array $rows, callable $exists, callable $genPassword): array
    {
        $valid = [];
        $skipped = [];
        $claimed = [];

        $position = 0;
        foreach ($rows as $row) {
            $position++;
            if (!is_array($row)) {
                $row = [];
            }
            $rowNumber = isset($row['_row']) ? (int)$row['_row'] : $position + 1;

            $username = preg_replace('/[^A-Za-z0-9:+_.@-]/', '', trim((string)($row['username'] ?? ''))) ?? '';
            $fullname = trim((string)($row['fullname'] ?? ''));
            $password = trim((string)($row['password'] ?? ''));

            $errors = [];
            $usernameLength = strlen($username);
            if ($usernameLength < 3 || $usernameLength > 45) {
                $errors[] = 'Username should be between 3 to 45 characters';
            }
            $fullnameLength = strlen($fullname);
            if ($fullnameLength < 2 || $fullnameLength > 35) {
                $errors[] = 'Full Name should be between 2 to 35 characters';
            }
            if ($password !== '') {
                $passwordLength = strlen($password);
                if ($passwordLength < 3 || $passwordLength > 35) {
                    $errors[] = 'Password should be between 3 to 35 characters';
                }
            }

            if ($errors !== []) {
                $skipped[] = [
                    'row' => $rowNumber,
                    'username' => $username,
                    'reason' => 'invalid',
                    'message' => implode('; ', $errors),
                ];
                continue;
            }

            if (isset($claimed[$username])) {
                $skipped[] = [
                    'row' => $rowNumber,
                    'username' => $username,
                    'reason' => 'duplicate',
                    'message' => 'Account already exists',
                ];
                continue;
            }

            $alreadyExists = (bool)$exists($username);
            if ($alreadyExists) {
                $claimed[$username] = true;
                $skipped[] = [
                    'row' => $rowNumber,
                    'username' => $username,
                    'reason' => 'duplicate',
                    'message' => 'Account already exists',
                ];
                continue;
            }

            $generated = $password === '';
            $serviceType = strtolower(trim((string)($row['service_type'] ?? '')));
            $accountType = strtolower(trim((string)($row['account_type'] ?? '')));

            $data = [
                'username' => $username,
                'fullname' => $fullname,
                'password' => $generated ? (string)$genPassword() : $password,
                'email' => trim((string)($row['email'] ?? '')),
                'phonenumber' => trim((string)($row['phonenumber'] ?? '')),
                'address' => trim((string)($row['address'] ?? '')),
                'city' => trim((string)($row['city'] ?? '')),
                'district' => trim((string)($row['district'] ?? '')),
                'state' => trim((string)($row['state'] ?? '')),
                'zip' => trim((string)($row['zip'] ?? '')),
                'coordinates' => trim((string)($row['coordinates'] ?? '')),
                'pppoe_username' => trim((string)($row['pppoe_username'] ?? '')),
                'pppoe_password' => trim((string)($row['pppoe_password'] ?? '')),
                'pppoe_ip' => trim((string)($row['pppoe_ip'] ?? '')),
                'service_type' => $serviceType === 'hotspot' ? 'Hotspot' : ($serviceType === 'pppoe' ? 'PPPoE' : 'Others'),
                'account_type' => $accountType === 'business' ? 'Business' : 'Personal',
            ];

            $claimed[$username] = true;
            $valid[] = [
                'row' => $rowNumber,
                'data' => $data,
                'generated' => $generated,
            ];
        }

        return ['valid' => $valid, 'skipped' => $skipped];
    }

    /**
     * Sample CSV offered to admins as a template for the expected format.
     */
    public static function sampleCsv(): string
    {
        $fp = fopen('php://temp', 'r+');
        if ($fp === false) {
            throw new RuntimeException('Unable to open temporary stream for sample CSV');
        }

        fputcsv($fp, [
            'username', 'fullname', 'password', 'email', 'phonenumber', 'address', 'city',
            'district', 'state', 'zip', 'service_type', 'account_type', 'coordinates',
        ]);
        fputcsv($fp, [
            'juan.delacruz', 'Juan Dela Cruz', '', 'juan@example.com', '09171234567',
            'Brgy. Poblacion, Cuartero, Capiz', 'Cuartero', '', '', '', 'Hotspot', 'Personal', '',
        ]);

        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);

        return (string)$csv;
    }

    /**
     * Turn a sparse grid (row number => column index => cell text) into the
     * parsed shape shared by the CSV and XLSX parsers: the first non-blank
     * row is the header, unknown and duplicate mapped columns are dropped
     * (first wins), blank data rows are skipped, and `_row` keeps the
     * actual spreadsheet/record row number.
     *
     * @param array<int, array<int, string>> $grid
     * @return array{columns: array<int, string>, rows: array<int, array<string, mixed>>}
     * @throws InvalidArgumentException when username or fullname is not mapped.
     */
    private static function buildParsed(array $grid): array
    {
        ksort($grid);

        $header = [];
        $headerRowNumber = null;
        foreach ($grid as $rowNumber => $cells) {
            if (self::isBlankRecord($cells)) {
                continue;
            }
            $header = $cells;
            $headerRowNumber = (int)$rowNumber;
            break;
        }

        $columns = [];
        foreach ($header as $idx => $cell) {
            $field = self::normalizeHeader((string)($cell ?? ''));
            if ($field !== null && !in_array($field, $columns, true)) {
                $columns[(int)$idx] = $field;
            }
        }

        $missing = [];
        foreach (['username', 'fullname'] as $required) {
            if (!in_array($required, $columns, true)) {
                $missing[] = $required;
            }
        }
        if ($missing !== []) {
            throw new InvalidArgumentException('Missing required column(s): ' . implode(', ', $missing));
        }

        $rows = [];
        foreach ($grid as $rowNumber => $cells) {
            if ((int)$rowNumber <= $headerRowNumber) {
                continue;
            }
            if (self::isBlankRecord($cells)) {
                continue;
            }

            $row = ['_row' => (int)$rowNumber];
            foreach ($columns as $idx => $field) {
                $row[$field] = trim((string)($cells[$idx] ?? ''));
            }
            $rows[] = $row;
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * Resolve the zip entry of the first worksheet: workbook.xml ->
     * first <sheet> r:id -> xl/_rels/workbook.xml.rels target, falling
     * back to xl/worksheets/sheet1.xml, then the first
     * xl/worksheets/*.xml entry.
     */
    private static function resolveWorksheetEntry(ZipArchive $zip): ?string
    {
        $workbookXml = $zip->getFromName('xl/workbook.xml');
        if ($workbookXml !== false && trim($workbookXml) !== '') {
            $workbook = self::loadXmlString($workbookXml);
            if ($workbook !== null) {
                $sheets = self::xpathNodes($workbook, '/*[local-name()="workbook"]/*[local-name()="sheets"]/*[local-name()="sheet"]');
                if ($sheets !== []) {
                    $rid = self::relationshipId($sheets[0]);
                    if ($rid !== '') {
                        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
                        if ($relsXml !== false && trim($relsXml) !== '') {
                            $rels = self::loadXmlString($relsXml);
                            if ($rels !== null) {
                                foreach (self::xpathNodes($rels, '/*[local-name()="Relationships"]/*[local-name()="Relationship"]') as $rel) {
                                    $relAttrs = $rel->attributes();
                                    if (isset($relAttrs['Id']) && (string)$relAttrs['Id'] === $rid && isset($relAttrs['Target'])) {
                                        $entry = self::normalizeWorksheetTarget((string)$relAttrs['Target']);
                                        if ($entry !== null && $zip->locateName($entry) !== false) {
                                            return $entry;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        if ($zip->locateName('xl/worksheets/sheet1.xml') !== false) {
            return 'xl/worksheets/sheet1.xml';
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && preg_match('#^xl/worksheets/[^/]+\.xml$#', $name) === 1) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The r:id value of a workbook <sheet> element, whatever prefix is
     * bound to the officeDocument relationships namespace.
     */
    private static function relationshipId(SimpleXMLElement $sheet): string
    {
        foreach ($sheet->getNamespaces(true) as $uri) {
            $attrs = $sheet->attributes($uri);
            if ($attrs !== null && isset($attrs['id']) && trim((string)$attrs['id']) !== '') {
                return trim((string)$attrs['id']);
            }
        }
        $attrs = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        if ($attrs !== null && isset($attrs['id']) && trim((string)$attrs['id']) !== '') {
            return trim((string)$attrs['id']);
        }
        $attrs = $sheet->attributes('r', true);
        if ($attrs !== null && isset($attrs['id'])) {
            return trim((string)$attrs['id']);
        }
        return '';
    }

    /**
     * Normalize a workbook relationship target (relative to xl/, or an
     * absolute package path) to a zip entry name.
     */
    private static function normalizeWorksheetTarget(string $target): ?string
    {
        $target = trim(str_replace('\\', '/', $target));
        if ($target === '' || str_contains($target, '://')) {
            return null;
        }
        $target = ltrim($target, '/');
        $entry = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;

        $parts = [];
        foreach (explode('/', $entry) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $entry = implode('/', $parts);

        return $entry === '' ? null : $entry;
    }

    /**
     * Cell text by type: t="s" shared string, t="inlineStr" concatenated
     * <t> under <is>, t="str" verbatim <v> text (a string/formula result,
     * so leading zeros survive), absent/numeric from <v> (numeric values
     * are normalized so 5.0 becomes "5"). String cells are returned
     * verbatim, preserving leading zeros such as phone numbers.
     *
     * @param array<int, string> $sharedStrings
     */
    private static function xlsxCellValue(SimpleXMLElement $cell, string $type, array $sharedStrings): string
    {
        $type = trim($type);

        if ($type === 'inlineStr') {
            $isNodes = self::xpathNodes($cell, './*[local-name()="is"]');
            return $isNodes === [] ? '' : self::descendantText($isNodes[0], 't');
        }

        $vNodes = self::xpathNodes($cell, './*[local-name()="v"]');
        $v = $vNodes === [] ? '' : (string)$vNodes[0];

        if ($type === 's') {
            $v = trim($v);
            if ($v === '' || !is_numeric($v)) {
                return '';
            }
            return $sharedStrings[(int)$v] ?? '';
        }

        if ($type === '' || $type === 'n') {
            return self::normalizeNumericValue($v);
        }

        return $v;
    }

    /**
     * Concatenated text of every descendant element with the given local
     * name (rich-text runs in shared and inline strings).
     */
    private static function descendantText(SimpleXMLElement $node, string $localName): string
    {
        $text = '';
        foreach (self::xpathNodes($node, './/*[local-name()="' . $localName . '"]') as $descendant) {
            $text .= (string)$descendant;
        }
        return $text;
    }

    /**
     * @return array<int, SimpleXMLElement>
     */
    private static function xpathNodes(SimpleXMLElement $node, string $expression): array
    {
        $result = $node->xpath($expression);
        return $result === false ? [] : $result;
    }

    private static function loadXmlString(string $xml): ?SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $result = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            return $result === false ? null : $result;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Row number from the trailing digits of a cell reference ("AA12" => 12).
     */
    private static function rowNumberFromCellRef(string $ref): ?int
    {
        if (preg_match('/(\d+)$/', trim($ref), $matches) !== 1) {
            return null;
        }
        $rowNumber = (int)$matches[1];
        return $rowNumber >= 1 ? $rowNumber : null;
    }

    /**
     * Column index from the letters of a cell reference (A=0, Z=25, AA=26).
     */
    private static function columnIndexFromRef(string $ref): ?int
    {
        if (preg_match('/^[A-Za-z]+/', trim($ref), $matches) !== 1) {
            return null;
        }
        $letters = strtoupper($matches[0]);
        $index = 0;
        $length = strlen($letters);
        for ($i = 0; $i < $length; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }
        return $index - 1;
    }

    /**
     * Normalize a numeric cell value: integer-valued numbers become integer
     * strings ("5.0" -> "5", "917" -> "917"); other numeric and non-numeric
     * values keep their plain text.
     */
    private static function normalizeNumericValue(string $value): string
    {
        $value = trim($value);
        if ($value === '' || !is_numeric($value)) {
            return $value;
        }

        if (preg_match('/^[+-]?\d+$/', $value) === 1) {
            $sign = '';
            $digits = $value;
            if (str_starts_with($digits, '+')) {
                $digits = substr($digits, 1);
            } elseif (str_starts_with($digits, '-')) {
                $sign = '-';
                $digits = substr($digits, 1);
            }
            $digits = ltrim($digits, '0');
            return $digits === '' ? '0' : $sign . $digits;
        }

        $float = (float)$value;
        if (is_finite($float) && floor($float) === $float) {
            return $float == 0.0 ? '0' : sprintf('%.0F', $float);
        }

        return $value;
    }

    /**
     * Whether every cell of a record is empty or whitespace
     * (a blank spreadsheet row, possibly only delimiters).
     */
    private static function isBlankRecord(array $record): bool
    {
        foreach ($record as $cell) {
            if (trim((string)($cell ?? '')) !== '') {
                return false;
            }
        }
        return true;
    }

    /**
     * Detect the delimiter from the first non-empty line by counting
     * commas, semicolons and tabs; the highest count wins and ties prefer
     * comma, then semicolon.
     */
    private static function detectDelimiter(string $text): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $firstLine = '';
        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $firstLine = $line;
                break;
            }
        }

        $delimiter = ',';
        $bestCount = substr_count($firstLine, ',');
        $semicolonCount = substr_count($firstLine, ';');
        if ($semicolonCount > $bestCount) {
            $delimiter = ';';
            $bestCount = $semicolonCount;
        }
        $tabCount = substr_count($firstLine, "\t");
        if ($tabCount > $bestCount) {
            $delimiter = "\t";
        }

        return $delimiter;
    }
}
