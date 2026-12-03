<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * إيميل كود الدعوة لصاحب طلب الدعوة (بيتبعت أول ما المالك يعمل الكود).
 */
class InviteCodeNotification extends Notification
{
    public function __construct(
        private readonly string $name,
        private readonly string $code,
        private readonly string $expiresOn,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('كود دعوتك لتسجيل شركتك في ODIR HR')
            ->salutation('فريق ODIR HR')
            ->greeting('أهلاً '.$this->name)
            ->line('وصلنا طلبك، وده كود الدعوة الخاص بيك:')
            ->line('**'.$this->code.'**')
            ->line('الكود صالح لمرة واحدة لحد '.$this->expiresOn.'.')
            ->action('سجّل شركتك الآن', url('/join/'.$this->code))
            ->line('لو الزر مفتحش، افتح صفحة التسجيل في odirhr.com وحط الكود في خانة «كود الدعوة».');
    }
}
