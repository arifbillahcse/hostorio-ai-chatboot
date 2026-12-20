<?php

declare(strict_types=1);

use Hostorio\Core\Env;

/**
 * Operator notifications (not anything sent to a customer). Merged into
 * Config under the `notifications.` prefix.
 */
return [
    /*
     * Where to send a "a customer needs a human" ping when someone taps
     * "Talk to a human" in the widget. Blank disables the email entirely —
     * the escalation still shows up in Admin > Conversations either way.
     */
    'escalation_email' => Env::get('ESCALATION_NOTIFY_EMAIL', ''),

    /*
     * From: address/name for anything core/Mailer.php sends. The default
     * domain is parsed out of APP_URL rather than needing its own setting —
     * every install already has that set.
     */
    'from_email' => Env::get('MAIL_FROM_ADDRESS', 'no-reply@' . (parse_url(
        (string) Env::get('APP_URL', ''),
        PHP_URL_HOST
    ) ?: 'localhost')),
    'from_name'  => Env::get('MAIL_FROM_NAME', Env::get('APP_NAME', 'Hostorio AI Chatbot')),
];
