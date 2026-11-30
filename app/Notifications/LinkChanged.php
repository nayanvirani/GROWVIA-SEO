<?php

namespace App\Notifications;

use App\Models\Backlink;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class LinkChanged extends Notification
{
    use Queueable;

    public function __construct(public Backlink $link, public string $title, public string $body) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['type' => 'link_changed', 'website_id' => $this->link->website_id, 'title' => $this->title, 'body' => $this->body,
            'url' => route('links.index', $this->link->website_id, false)];
    }
}
