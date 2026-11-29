<?php

declare(strict_types=1);

namespace IwacSearch\Form;

use Laminas\Form\Element\Csrf;
use Laminas\Form\Form;

/**
 * Minimal form for the maintenance page.
 *
 * Carries only a CSRF token — the action (reindex, stopwords, synonyms,
 * analytics, retry, cleanup) is determined by the route the form posts to,
 * not by a hidden field: one POST endpoint per action, so nothing in the
 * payload needs to discriminate.
 *
 * The controller builds one instance per action and the page wraps each
 * submit button in its own <form>; the reindex form also carries an
 * `allow_shrink` checkbox, written in the view and read from the POST.
 *
 * @extends Form<array<string, mixed>>
 */
class MaintenanceForm extends Form
{
    public function init(): void
    {
        $this->add([
            'name'    => 'maintenance_csrf',
            'type'    => Csrf::class,
            'options' => [
                'csrf_options' => [
                    // 10 min — generous enough that a reload doesn't expire
                    // the token, tight enough that a stale tab can't replay
                    // an old token after a long idle.
                    'timeout' => 600,
                ],
            ],
        ]);
    }
}
