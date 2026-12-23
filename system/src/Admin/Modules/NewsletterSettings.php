<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Core\Newsletter;
use Talea\Core\Response;

/** The newsletter's connection to a mailing service (formerly folded into Features – the settings keys stay). Shown while the feature is on. */
final class NewsletterSettings extends Settings
{
    public const string IDENT = 'newsletter_settings';
    public const string NAME = 'Newsletter';
    public const string EXTENSION = 'newsletter_signup';

    protected function tab(string $tab): string
    {
        return 'newsletter';
    }

    /** Compared after the save is over: a save refused for want of a fresh proof has put the old values back by then. */
    protected function actionSave(): Response
    {
        $before = Newsletter::connection($this->app->settings());
        $response = parent::actionSave();
        Newsletter::connectionChanged($this->app, $before);

        return $response;
    }
}
