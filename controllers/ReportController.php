<?php
/**
 * controllers/ReportController.php
 *
 * Request handler for the Reports module. Requested directly, like the other module
 * controllers:  controllers/ReportController.php?action=...
 *
 *   GET  action=catalog   report list, sections, filter options, current user
 *   GET  action=stats     dashboard counts (real records only)
 *   GET  action=run       report=<key> page= per_page= all=1 filters[name]=value
 *   POST action=export    report=<key> format=xlsx|pdf filters[name]=value csrf_token=...
 *
 * Every response is JSON {success, message, data, errors} except a successful export,
 * which streams the file. Nothing is written to disk, so there are no export files
 * that could be guessed or fetched later.
 *
 * Security
 *   - Role and account status are read from the database on every request, then checked
 *     with ssc_can_access('reports.php', role), the same rule Page.php applies.
 *   - Filters are validated against each report's own whitelist, ids must exist.
 *   - Exports are POST only and need the CSRF token (X-CSRF-Token header or csrf_token field).
 *   - Report data rules (confidential concerns, unpublished results, survey anonymity)
 *     live in ReportModel and apply to the screen, print and both exports alike.
 *
 * PDF and Excel need Composer packages: composer require dompdf/dompdf phpoffice/phpspreadsheet
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/sidebar-menu.php';
require_once __DIR__ . '/../models/Report.php';
require_once __DIR__ . '/../models/ActivityLog.php';

if (session_status() === PHP_SESSION_NONE) {
    // Must match auth/guard.php and controllers/LoginController.php so the same session is read.
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

final class ReportController
{
    private PDO $db;
    private ReportModel $model;
    private array $viewer = [];

    public function __construct()
    {
        $this->db    = (new Database())->getConnection();
        $this->model = new ReportModel($this->db);
    }

    public function handle(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        try {
            $this->authenticate();

            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            $action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');

            switch ($action) {
                case 'catalog':
                    $this->requireMethod($method, 'GET');
                    $this->catalog();
                    break;
                case 'stats':
                    $this->requireMethod($method, 'GET');
                    $this->ok(['stats' => $this->model->dashboard($this->viewer)]);
                    break;
                case 'run':
                    $this->requireMethod($method, 'GET');
                    $this->run();
                    break;
                case 'export':
                    $this->requireMethod($method, 'POST');
                    $this->verifyCsrf();
                    $this->export();
                    break;
                default:
                    throw new ReportException('Unknown action.', 404);
            }
        } catch (ReportException $e) {
            $this->fail($e->getMessage(), $e->getCode() ?: 422, $e->getErrors());
        } catch (Throwable $e) {
            error_log('[ReportController] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            $this->fail('Something went wrong while building the report. Please try again.', 500);
        }
    }

    /* ------------------------------------------------------------------
     * Access control
     * ---------------------------------------------------------------- */

    private function authenticate(): void
    {
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) {
            throw new ReportException('Please sign in again.', 401);
        }

        $st = $this->db->prepare(
            'SELECT u.status, r.role_name FROM ssc_users u LEFT JOIN ssc_roles r ON r.role_id = u.role_id WHERE u.user_id = :id'
        );
        $st->execute([':id' => $uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        if (!$row || $row['status'] !== 'active') {
            throw new ReportException('Your account is not active.', 401);
        }

        $role = ssc_normalize_role($row['role_name'] ?? '');
        if (!ssc_can_access('reports.php', $role) || !in_array($role, ['superadmin', 'admin'], true)) {
            throw new ReportException('Your role cannot open Reports.', 403);
        }

        $this->viewer = [
            'user_id'  => $uid,
            'role'     => $role,
            'is_super' => $role === 'superadmin',
            'is_admin' => true,
        ];
    }

    private function requireMethod(string $actual, string $expected): void
    {
        if ($actual !== $expected) {
            header('Allow: ' . $expected);
            throw new ReportException('This action needs a ' . $expected . ' request.', 405);
        }
    }

    private function verifyCsrf(): void
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        $known = (string) ($_SESSION['csrf_token'] ?? '');
        if ($known === '' || !is_string($token) || !hash_equals($known, $token)) {
            throw new ReportException('Your session token is invalid or expired. Reload the page and try again.', 403);
        }
    }

    /* ------------------------------------------------------------------
     * Read actions
     * ---------------------------------------------------------------- */

    private function catalog(): void
    {
        $data = $this->model->catalog($this->viewer);
        $data['options'] = $this->model->options($this->viewer);
        $data['viewer']  = [
            'name'       => $this->generatedBy(),
            'role'       => $this->viewer['role'],
            'role_label' => ssc_role_label($this->viewer['role']),
        ];
        $this->ok($data);
    }

    /** Validates the request and builds one report. Used by the screen, print and both exports. */
    private function build(array $src, int $page, int $perPage, bool $all): array
    {
        $key = (string) ($src['report'] ?? '');
        $def = ReportModel::definition($key);
        if ($def === null) {
            throw new ReportException('That report does not exist.', 404);
        }

        $raw = isset($src['filters']) && is_array($src['filters']) ? $src['filters'] : [];
        [$clean, $errors] = ReportModel::cleanFilters($def, $raw);
        if (!$errors) {
            $errors = $this->model->validateRefs($def, $clean);
        }
        if ($errors) {
            throw new ReportException('Please check the filters.', 422, $errors);
        }

        $data = $this->model->run($key, $clean, $this->viewer, $page, $perPage, $all);
        $data['meta'] = [
            'institution'  => ReportModel::INSTITUTION,
            'body'         => ReportModel::BODY,
            'title'        => $data['title'],
            'term_label'   => $data['term_label'],
            'generated_at' => date('M d, Y h:i A'),
            'generated_by' => $this->generatedBy(),
            'filters'      => $this->model->describeFilters($def, $clean),
        ];
        return $data;
    }

    private function run(): void
    {
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = (int) ($_GET['per_page'] ?? 25);
        $all     = ($_GET['all'] ?? '') === '1';

        $data = ReportModel::display($this->build($_GET, $page, $perPage, $all));
        foreach ($data['columns'] as &$c) {
            unset($c['map']);
        }
        unset($c);
        $this->ok($data);
    }

    private function generatedBy(): string
    {
        $name = trim((string) ($_SESSION['full_name'] ?? ''));
        return $name !== '' ? $name : $this->model->userName2($this->viewer['user_id']);
    }

    /* ------------------------------------------------------------------
     * Export
     * ---------------------------------------------------------------- */

    private function export(): void
    {
        $format = (string) ($_POST['format'] ?? '');
        if (!in_array($format, ['xlsx', 'pdf'], true)) {
            throw new ReportException('Choose PDF or Excel.', 422, ['format' => 'Choose PDF or Excel.']);
        }

        $data = $this->build($_POST, 1, 25, true);

        if ($format === 'xlsx') {
            $this->exportXlsx($data);
        } else {
            $this->exportPdf($data);
        }
    }

    private function loadLibraries(string $class): void
    {
        $autoload = __DIR__ . '/../vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
        if (!class_exists($class)) {
            throw new ReportException(
                'Exporting needs two libraries that are not installed yet. In the project folder run: composer require dompdf/dompdf phpoffice/phpspreadsheet',
                501
            );
        }
    }

    private function fileName(array $data, string $ext): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($data['title'])), '-');
        return ($slug !== '' ? $slug : 'report') . '_' . date('Ymd-His') . '.' . $ext;
    }

    private function startDownload(string $mime, string $name): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Pragma: no-cache');
    }

    private function filtersText(array $meta): string
    {
        if (!$meta['filters']) {
            return 'None';
        }
        return implode('; ', array_map(static fn(array $f): string => $f[0] . ': ' . $f[1], $meta['filters']));
    }

    private function exportXlsx(array $data): void
    {
        $this->loadLibraries('PhpOffice\\PhpSpreadsheet\\Spreadsheet');

        $ss    = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $title = mb_substr((string) preg_replace('/[\\\\\/?*\[\]:]/', '', $data['title']), 0, 31);
        $sheet->setTitle($title !== '' ? $title : 'Report');

        $meta = $data['meta'];
        $cols = $data['columns'];
        $n    = max(1, count($cols));
        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($n);
        $text = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;
        $num  = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC;

        $row = 1;
        $line = function (string $value, array $font = []) use ($sheet, &$row, $last, $n, $text): void {
            $sheet->setCellValueExplicit('A' . $row, $value, $text);
            if ($n > 1) {
                $sheet->mergeCells("A$row:$last$row");
            }
            if ($font) {
                $sheet->getStyle('A' . $row)->getFont()->applyFromArray($font);
            }
            $row++;
        };

        $line($meta['institution'], ['bold' => true, 'size' => 13]);
        $line($meta['body']);
        $line($meta['title'], ['bold' => true, 'size' => 12]);
        if ($meta['term_label']) {
            $line('Academic term: ' . $meta['term_label']);
        }
        $line('Date generated: ' . $meta['generated_at']);
        $line('Generated by: ' . $meta['generated_by']);
        $line('Applied filters: ' . $this->filtersText($meta));
        $row++;

        foreach ($data['summary'] as $s) {
            $sheet->setCellValueExplicit('A' . $row, $s['label'], $text);
            $this->xlsxCell($sheet, 'B' . $row, $s['value'], ['type' => $s['type'] ?? 'int', 'map' => null], $text, $num);
            $sheet->getStyle('A' . $row)->getFont()->setBold(true);
            $row++;
        }
        if ($data['summary']) {
            $row++;
        }
        foreach ($data['notes'] as $note) {
            $line($note, ['italic' => true]);
        }
        if ($data['notes']) {
            $row++;
        }

        $headerRow = $row;
        foreach ($cols as $i => $c) {
            $coord = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1) . $row;
            $sheet->setCellValueExplicit($coord, $c['label'], $text);
        }
        $sheet->getStyle("A$row:$last$row")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '35209B']],
            'alignment' => ['wrapText' => true, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $row++;

        foreach ($data['rows'] as $r) {
            foreach ($cols as $i => $c) {
                $coord = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1) . $row;
                $this->xlsxCell($sheet, $coord, $r[$c['key']] ?? null, $c, $text, $num);
            }
            $row++;
        }
        if (!$data['rows']) {
            $sheet->setCellValueExplicit('A' . $row, 'No records match the selected filters.', $text);
        }

        for ($i = 1; $i <= $n; $i++) {
            $sheet->getColumnDimensionByColumn($i)->setAutoSize(true);
        }
        $sheet->freezePane('A' . ($headerRow + 1));
        $sheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setFitToPage(true);

        ActivityLog::write('reports', 'export', null, 'Exported report "' . $data['title'] . '" to Excel.', $this->viewer['user_id'], $this->db);
        $this->startDownload('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $this->fileName($data, 'xlsx'));
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss))->save('php://output');
        exit;
    }

    /** Writes one value with its real type. Text is always stored as text, so a value like =1+1 is never run as a formula. */
    private function xlsxCell($sheet, string $coord, $value, array $col, string $text, string $num): void
    {
        $type = $col['type'];

        if ($value === null || $value === '') {
            $sheet->setCellValueExplicit($coord, '—', $text);
            return;
        }

        switch ($type) {
            case 'int':
            case 'decimal':
                $sheet->setCellValueExplicit($coord, (float) $value, $num);
                $sheet->getStyle($coord)->getNumberFormat()->setFormatCode($type === 'int' ? '#,##0' : '0.0');
                return;
            case 'percent':
                $sheet->setCellValueExplicit($coord, (float) $value / 100, $num);
                $sheet->getStyle($coord)->getNumberFormat()->setFormatCode('0.0%');
                return;
            case 'date':
            case 'datetime':
                $t = strtotime((string) $value);
                if ($t) {
                    $sheet->setCellValueExplicit($coord, \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($t), $num);
                    $sheet->getStyle($coord)->getNumberFormat()->setFormatCode($type === 'date' ? 'mmm dd, yyyy' : 'mmm dd, yyyy h:mm AM/PM');
                    return;
                }
                break;
        }
        $sheet->setCellValueExplicit($coord, ReportModel::formatValue($value, $col), $text);
    }

    private function exportPdf(array $data): void
    {
        $this->loadLibraries('Dompdf\\Dompdf');

        $d     = ReportModel::display($data);
        $meta  = $d['meta'];
        $cols  = $d['columns'];
        $right = ['int', 'decimal', 'percent', 'bytes'];
        $h     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>
            @page { margin: 16mm 12mm 18mm 12mm; }
            body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #1f2430; }
            .head { text-align: center; margin-bottom: 10px; }
            .inst { font-size: 12pt; font-weight: bold; color: #200082; }
            .body { font-size: 9pt; color: #35209B; }
            .title { font-size: 11pt; font-weight: bold; margin-top: 6px; }
            table.meta { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
            table.meta td { padding: 2px 4px; font-size: 8pt; vertical-align: top; }
            table.meta td.k { width: 18%; color: #5b6070; }
            table.sum { border-collapse: collapse; margin-bottom: 8px; }
            table.sum td { border: 1px solid #d9d9e3; padding: 3px 8px; }
            table.sum td.k { background: #e9e5f5; }
            table.data { width: 100%; border-collapse: collapse; }
            table.data th { background: #35209B; color: #ffffff; text-align: left; padding: 4px 5px; font-size: 7.5pt; }
            table.data td { border-bottom: 1px solid #d9d9e3; padding: 3px 5px; vertical-align: top; }
            thead { display: table-header-group; }
            tr { page-break-inside: avoid; }
            .r { text-align: right; }
            .note { color: #5b6070; font-style: italic; margin: 2px 0; }
            .empty { text-align: center; padding: 14px; color: #5b6070; }
        </style></head><body>';

        $html .= '<div class="head"><div class="inst">' . $h($meta['institution']) . '</div><div class="body">' . $h($meta['body'])
            . '</div><div class="title">' . $h($meta['title']) . '</div></div>';

        $html .= '<table class="meta">';
        if ($meta['term_label']) {
            $html .= '<tr><td class="k">Academic term</td><td>' . $h($meta['term_label']) . '</td></tr>';
        }
        $html .= '<tr><td class="k">Date generated</td><td>' . $h($meta['generated_at']) . '</td></tr>'
            . '<tr><td class="k">Generated by</td><td>' . $h($meta['generated_by']) . '</td></tr>'
            . '<tr><td class="k">Applied filters</td><td>' . $h($this->filtersText($meta)) . '</td></tr></table>';

        if ($d['summary']) {
            $html .= '<table class="sum"><tr>';
            foreach ($d['summary'] as $s) {
                $html .= '<td class="k">' . $h($s['label']) . '</td><td><b>' . $h($s['display']) . '</b></td>';
            }
            $html .= '</tr></table>';
        }
        foreach ($d['notes'] as $note) {
            $html .= '<div class="note">' . $h($note) . '</div>';
        }

        $html .= '<table class="data"><thead><tr>';
        foreach ($cols as $c) {
            $html .= '<th' . (in_array($c['type'], $right, true) ? ' class="r"' : '') . '>' . $h($c['label']) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($d['rows'] as $r) {
            $html .= '<tr>';
            foreach ($cols as $c) {
                $html .= '<td' . (in_array($c['type'], $right, true) ? ' class="r"' : '') . '>' . $h($r[$c['key']]) . '</td>';
            }
            $html .= '</tr>';
        }
        if (!$d['rows']) {
            $html .= '<tr><td class="empty" colspan="' . max(1, count($cols)) . '">No records match the selected filters.</td></tr>';
        }
        $html .= '</tbody></table></body></html>';

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $pdf = new \Dompdf\Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', count($cols) > 6 ? 'landscape' : 'portrait');
        $pdf->render();

        $canvas = $pdf->getCanvas();
        $font   = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $w = $canvas->get_width();
        $ht = $canvas->get_height();
        $canvas->page_text(34, $ht - 30, $meta['body'] . ' – ' . $meta['title'], $font, 7, [0.35, 0.37, 0.44]);
        $canvas->page_text($w - 90, $ht - 30, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, [0.35, 0.37, 0.44]);

        ActivityLog::write('reports', 'export', null, 'Exported report "' . $data['title'] . '" to PDF.', $this->viewer['user_id'], $this->db);
        $this->startDownload('application/pdf', $this->fileName($data, 'pdf'));
        echo $pdf->output();
        exit;
    }

    /* ------------------------------------------------------------------
     * Responses
     * ---------------------------------------------------------------- */

    private function ok(array $data, string $message = ''): void
    {
        $this->json(['success' => true, 'message' => $message, 'data' => $data, 'errors' => (object) []], 200);
    }

    private function fail(string $message, int $code, array $errors = []): void
    {
        $code = in_array($code, [401, 403, 404, 405, 422, 500, 501, 503], true) ? $code : 422;
        $this->json(['success' => false, 'message' => $message, 'data' => null, 'errors' => (object) $errors], $code);
    }

    private function json(array $payload, int $code): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}

(new ReportController())->handle();