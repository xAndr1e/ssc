<?php
// Placeholder so a successful login has somewhere to land.
class DashboardController {
    public function index(): void {
        $user = Session::user() ?? redirect('/login');
        header('Cache-Control: no-store');
        View::render('dashboard/index', ['title' => 'Dashboard', 'user' => $user], 'auth');
    }
}
