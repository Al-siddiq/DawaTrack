<?php

declare(strict_types=1);

namespace App\Controllers\Web;

use CodeIgniter\Shield\Controllers\MagicLinkController as ShieldMagicLinkController;
use Throwable;

final class MagicLinkController extends ShieldMagicLinkController
{
    /** Keep Shield's form and verification. Do not disclose account or delivery status. */
    public function loginAction()
    {
        if (! setting('Auth.allowMagicLinkLogins')) {
            return redirect()->route('login')->with('error', lang('Auth.magicLinkDisabled'));
        }

        if (! $this->validateData($this->request->getPost(), $this->getValidationRules(), [], config('Auth')->DBGroup)) {
            return redirect()->route('magic-link')->with('errors', $this->validator->getErrors());
        }

        $email = (string) $this->request->getPost('email');
        // Finish the same response before account lookup and SMTP where the SAPI supports it.
        register_shutdown_function(static function () use ($email): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            try {
                service('ownerInvitationService')->requestSignInLink($email);
            } catch (Throwable $error) {
                log_message('error', 'sign_in_link_failed {exception_class}', ['exception_class' => $error::class]);
            }
        });

        return $this->displayMessage();
    }
}
