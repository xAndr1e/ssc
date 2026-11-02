<?php
require_once APP_PATH . '/models/Announcement.php';
require_once APP_PATH . '/models/Event.php';

class HomeController {
    public function index(): void {
        View::render('home/index', [
            'title'         => 'Home',
            'announcements' => Announcement::latestPublished(3),
            'events'        => Event::upcomingPublished(4),
            'quickLinks'    => [
                ['users', 'Officer Directory',     'Meet the SSC Officers.',            '/officers'],
                ['flag',  'Student Organizations', 'Discover Student Organizations.',   '/organizations'],
                ['bell',  'Announcements',         'Stay Updated.',                     '/announcements'],
                ['cal',   'Events & Activities',   'Be Part of the Community.',         '/events'],
                ['info',  'About SSC',             'Learn More About Us.',              '/about'],
            ],
        ]);
    }
}
