<?php
class View {
    public static function render(string $view, array $data = [], string $layout = 'main'): void {
        extract($data);
        ob_start();
        require APP_PATH . "/views/$view.php";
        $content = ob_get_clean();
        require APP_PATH . "/views/layouts/$layout.php";
    }
    public static function partial(string $name, array $data = []): void {
        extract($data);
        require APP_PATH . "/views/$name.php";
    }
}
