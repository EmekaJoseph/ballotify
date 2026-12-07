<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * To an organiser about their account's validity period:
 * 'soon' = it ends within 3 days; 'expired' = it has ended and the dashboard is locked.
 */
class AccountValidityNotice extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $account, public string $kind) {}

    public function envelope(): Envelope
    {
        if ($this->kind === 'expired') {
            return new Envelope(subject: 'Your ' . config('app.name') . ' account has expired');
        }
        $days = (int) $this->account->access_days_left;

        return new Envelope(subject: 'Your ' . config('app.name') . ' account expires in ' . $days . ($days === 1 ? ' day' : ' days'));
    }

    public function content(): Content
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');
        $until = $this->account->access_expires_at?->timezone(config('app.timezone'))->format('j M Y, g:i a');
        $expired = $this->kind === 'expired';

        return new Content(view: 'mail.receipt', with: [
            'heading' => $expired ? 'Your account has expired' : 'Your account expires soon',
            'title' => $this->account->name,
            'greeting' => 'Hello ' . $this->account->name . ',',
            'intro' => $expired
                ? 'The validity period of your organiser account has ended, so your dashboard is locked. Your events are not affected: voting that is open carries on, and results stay as they are.'
                : 'The validity period of your organiser account is ending soon. After that your dashboard will be locked until the account is renewed. Your events will not be affected.',
            'rows' => array_filter([
                'Account' => $this->account->email,
                $expired ? 'Expired on' : 'Valid until' => $until,
                'Days left' => $expired ? null : (string) $this->account->access_days_left,
            ], fn ($v) => $v !== null),
            'footnote' => 'To renew your account, contact Agudatechy.',
            'link' => "{$frontend}/dashboard",
            'linkLabel' => 'Open my dashboard',
        ]);
    }
}
