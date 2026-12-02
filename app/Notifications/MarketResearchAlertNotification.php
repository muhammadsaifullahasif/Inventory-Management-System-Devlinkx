<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One digest per alert check, however many alerts it raised, so a large catalogue
 * does not flood the bell or the inbox.
 */
class MarketResearchAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;

    private const LINES = 10;

    /** @param  list<string>  $messages */
    public function __construct(public array $messages, public bool $email = false) {}

    public function via(object $notifiable): array
    {
        return $this->email ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject('Market Research: ' . $this->headline());

        foreach (array_slice($this->messages, 0, self::LINES) as $message) {
            $mail->line($message);
        }
        if (count($this->messages) > self::LINES) {
            $mail->line('...and ' . (count($this->messages) - self::LINES) . ' more.');
        }

        return $mail->action('Open Market Research', route('market-research.index'));
    }

    public function toArray(object $notifiable): array
    {
        $more = count($this->messages) - 1;

        return [
            'type' => 'market_research_alert',
            'count' => count($this->messages),
            'message' => $this->headline() . ': ' . $this->messages[0] . ($more > 0 ? " (+{$more} more)" : ''),
        ];
    }

    private function headline(): string
    {
        return count($this->messages) === 1 ? '1 alert' : count($this->messages) . ' alerts';
    }
}
