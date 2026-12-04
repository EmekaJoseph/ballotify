<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** To each platform admin: "<name> signed up and is waiting for your approval." */
class NewAccountAwaitingApproval extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $newUser) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "New account awaiting approval: {$this->newUser->name}");
    }

    public function content(): Content
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        return new Content(view: 'mail.receipt', with: [
            'heading' => 'New account awaiting approval',
            'title' => $this->newUser->name,
            'greeting' => 'Hello,',
            'intro' => 'Someone has just created an organiser account on ' . config('app.name') . '. They can’t create events until you approve them.',
            'rows' => [
                'Name' => $this->newUser->name,
                'Email' => $this->newUser->email,
                'Signed up' => $this->newUser->created_at?->timezone(config('app.timezone'))->format('j M Y, g:i a'),
            ],
            'footnote' => 'Approve or decline them on the Admin page, under Users › Awaiting approval.',
            'link' => "{$frontend}/dashboard/admin",
            'linkLabel' => 'Review new accounts',
        ]);
    }
}
