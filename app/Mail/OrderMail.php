<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class OrderMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * Create a new message instance.
     *
     * @return void
     */

    public string $name;
    public mixed $orderId;
    public mixed $message;

    /**
     * $subject is optional: existing order-status mail keeps "Order
     * Notification" (build() falls back to it), while a later caller - the
     * review reminder - can give the mail its own subject. Assigning it
     * straight to the inherited Mailable::$subject lets Mail::fake()
     * assertions read it without calling build().
     */
    public function __construct($name, $orderId, $message, ?string $subject = null)
    {
        $this->name    = $name;
        $this->orderId = $orderId;
        $this->message = $message;
        $this->subject = $subject;
    }

    public function build()
    {
        return $this->subject($this->subject ?: 'Order Notification')->markdown('emails.order');
    }
}
