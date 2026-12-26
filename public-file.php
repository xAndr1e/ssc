<?php
declare(strict_types=1);

/**
 * Streams a public document or a public announcement attachment.
 *   public-file.php?type=document&id=N              (shows PDFs and images inline)
 *   public-file.php?type=document&id=N&download=1   (forces a download)
 *   public-file.php?type=attachment&slug=S&id=N     (attachment of a public announcement)
 * Anything that is not public, not active or not inside /uploads returns 404.
 */
require_once __DIR__ . '/controllers/PublicController.php';

(new PublicController())->serveFile();