<?php
// path => [Controller, method]. Controllers check REQUEST_METHOD themselves.
return [
    '/'          => ['HomeController', 'index'],
    '/login'     => ['AuthController', 'login'],     // GET = form, POST = submit
    '/logout'    => ['AuthController', 'logout'],    // POST only
    '/dashboard' => ['DashboardController', 'index'], // placeholder, requires login
    // '/forgot-password' => ['AuthController', 'forgot'],
    // '/officers'      => ['OfficerController', 'index'],
    // '/organizations' => ['OrganizationController', 'index'],
    // '/announcements' => ['AnnouncementController', 'index'],
    // '/events'        => ['EventController', 'index'],
    // '/about'         => ['AboutController', 'index'],
];
