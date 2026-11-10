<?php
/**
 * controllers/Page.php
 * Decides which view fragment the shell (portal.php) shows.
 *
 *   portal.php?page=dashboard   -> views/dashboard.php
 *
 * - Only slugs that exist in config/sidebar-menu.php can be loaded (whitelist),
 *   so ?page=../../config/db can never include anything else.
 * - The user's role is checked here, so views don't need their own guard.
 */

require_once __DIR__ . '/../config/sidebar-menu.php';

class Page
{
    private const DEFAULT_PAGE = 'dashboard';

    private string $role;
    private string $slug  = '';
    private string $title = '';
    private int $status   = 200;

    public function __construct()
    {
        $this->role = ssc_normalize_role($_SESSION['user']['role'] ?? '');

        $requested = $_GET['page'] ?? self::DEFAULT_PAGE;
        $this->resolve(is_string($requested) ? strtolower(trim($requested)) : '');

        // Fragments check this constant so they can't be run on their own.
        if (!defined('SSC_PORTAL')) {
            define('SSC_PORTAL', true);
        }

        http_response_code($this->status); // must happen before any output
    }

    private function resolve(string $requested): void
    {
        foreach (ssc_sidebar_menu() as $section) {
            foreach ($section['items'] as $item) {
                if (basename($item['page'], '.php') !== $requested) {
                    continue;
                }

                if (!in_array($this->role, $item['roles'], true)) {
                    $this->status = 403;
                    $this->title  = 'Access denied';
                    return;
                }

                if (!is_file($this->viewPath($requested))) {
                    $this->status = 404;
                    $this->title  = 'Page not found';
                    return;
                }

                $this->slug  = $requested;
                $this->title = $item['label'];
                return;
            }
        }

        $this->status = 404;
        $this->title  = 'Page not found';
    }

    private function viewPath(string $slug): string
    {
        return __DIR__ . '/../views/' . $slug . '.php';
    }

    /** Slug of the current page (used by the sidebar for the active link) */
    public function getPage(): string
    {
        return $this->slug; // '' on 403/404, so no sidebar link is highlighted
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    /** Prints the view fragment (or an error message) */
    public function render(): void
    {
        if ($this->status === 403) {
            echo '<div class="ssc-empty"><i class="fa-solid fa-lock"></i>'
               . '<h2>Access denied</h2><p>Your role does not have permission to view this page.</p></div>';
            return;
        }

        if ($this->status === 404) {
            echo '<div class="ssc-empty"><i class="fa-solid fa-circle-question"></i>'
               . '<h2>Page not found</h2><p>The page you requested does not exist.</p></div>';
            return;
        }

        // Closure keeps the view's variables out of the shell's scope
        (static function (string $file): void {
            include $file;
        })($this->viewPath($this->slug));
    }
}