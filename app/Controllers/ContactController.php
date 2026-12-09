<?php
namespace App\Controllers;

use App\Core\Controller;
use App\Core\Mailer;
use App\Core\Notify;
use App\Core\Schema;
use App\Core\Seo;
use App\Core\Session;
use App\Core\Validator;
use App\Models\Message;

class ContactController extends Controller
{
    public function index(): void
    {
        $seo = Seo::make()
            ->title('Contact Us — Ngong Road, Nairobi')
            ->description(
                'Visit Tack Rack off Ngong Road, near the Chequered Flag opposite '
                . 'St Christophers School, Nairobi. Call '
                . setting('contact_phone') . ', email or message us on WhatsApp.'
            )
            ->canonical(url('/contact'))
            ->schema(Schema::breadcrumbs(['Home' => url('/'), 'Contact' => null]))
            ->schema([
                '@type'      => 'ContactPage',
                'name'       => 'Contact Tack Rack',
                'url'        => url('/contact'),
                'mainEntity' => ['@id' => Schema::id('organisation')],
                'isPartOf'   => ['@id' => Schema::id('website')],
            ]);

        $this->view('site.contact', [
            'seo'       => $seo,
            'bodyClass' => 'page-contact',
            'errors'    => Session::errors(),
        ]);

        Session::clearOld();
    }

    public function submit(): void
    {
        $validator = new Validator($_POST);
        $validator->honeypot()
            ->require('name', 'Your name')->max('name', 150, 'Your name')
            ->require('email', 'Email address')->email('email')->max('email', 190, 'Email address')
            ->phone('phone')->max('phone', 60, 'Phone number')
            ->max('subject', 200, 'Subject')
            ->require('body', 'Message')->min('body', 10, 'Message')->max('body', 5000, 'Message');

        if ($validator->fails()) {
            Session::flashErrors($validator->errors());
            Session::flashInput($_POST);
            Session::flash('error', $validator->formError()
                ?? 'Please correct the highlighted fields and try again.');
            $this->redirect('/contact');
        }

        (new Message())->create([
            'name'       => $validator->value('name'),
            'email'      => $validator->value('email'),
            'phone'      => $validator->value('phone') ?: null,
            'subject'    => $validator->value('subject') ?: 'Website enquiry',
            'body'       => $validator->value('body'),
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);

        $recipient = (string) setting('contact_email', '');
        if ($recipient !== '') {
            Mailer::send(
                $recipient,
                'Website enquiry: ' . ($validator->value('subject') ?: 'No subject'),
                '<div style="font:14px/1.6 Helvetica,Arial,sans-serif">'
                    . '<p><strong>' . e($validator->value('name')) . '</strong><br>'
                    . e($validator->value('email')) . '<br>' . e($validator->value('phone')) . '</p>'
                    . '<p>' . nl2br(e($validator->value('body'))) . '</p></div>',
                $validator->value('email')
            );
        }

        Notify::contactReceived([
            'name'    => $validator->value('name'),
            'email'   => $validator->value('email'),
            'phone'   => $validator->value('phone'),
            'subject' => $validator->value('subject') ?: 'Website enquiry',
        ]);

        Session::clearOld();
        Session::flash('success', 'Thank you. Your message has reached us and we will reply shortly.');
        $this->redirect('/contact');
    }
}
