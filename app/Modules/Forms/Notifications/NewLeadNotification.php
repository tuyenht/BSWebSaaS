<?php

namespace App\Modules\Forms\Notifications;

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\LeadAnswers;
use App\Modules\Forms\Support\NotifyRecipients;
use App\Modules\Shared\Contracts\MailFailureRecorder;
use App\Modules\Shared\Contracts\TenantMailConfigurator;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\MailText;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Jobs\WithinSite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * Notifies the form's recipients (forms.notify_emails) that a new lead arrived, in the site's
 * locale. The lead's answers are listed under the form's field labels (LeadAnswers); spam is never
 * sent. Files the visitor sent are only counted («N tệp đính kèm»): never attached, never linked —
 * they are opened in the lead's page, behind its permission, which the mail's button opens.
 *
 * Queued, so the visitor's request never waits on SMTP. The worker has none of the request's state:
 * it re-enters the website (WithinSite: transaction + SET LOCAL app.current_site_id + CurrentSite)
 * and re-applies the website's mailer before it writes the mail. The queued payload carries the
 * lead's and the form's ids only, never what the visitor typed: the worker reads the lead again
 * inside that website, so a lead of another website, or one deleted meanwhile, sends nothing.
 * SubmitForm pushes it once the request's transaction has committed, so the worker always finds the lead.
 */
final class NewLeadNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Website the lead belongs to, taken from the request that received it. */
    public ?int $siteId = null;

    /** @var list<string> the addresses it is for, so a mail that failed for good is logged with them */
    public array $recipients = [];

    private int $submissionId;

    private int $formId;

    private ?FormSubmission $submission;

    private ?Form $form;

    /**
     * @param  string|null  $leadUrl  the admin address that opens this lead (by its ulid), built in the request on the website's own host
     */
    public function __construct(
        FormSubmission $submission,
        Form $form,
        private readonly int $files = 0,
        private readonly ?string $leadUrl = null,
    ) {
        $this->submission = $submission;
        $this->form = $form;
        $this->submissionId = $submission->id;
        $this->formId = $form->id;
    }

    /**
     * Bind the website the lead came in on (the request's), and the addresses it goes to.
     *
     * @param  list<string>  $recipients
     */
    public function forCurrentSite(array $recipients): static
    {
        $current = app(CurrentSite::class);
        $this->siteId = $current->hasId() ? $current->id() : null;
        $this->recipients = $recipients;

        return $this;
    }

    /**
     * The worker re-enters the lead's website before anything is read or sent. A lead always has a
     * website; without one nothing could be read under RLS, so no middleware means nothing is sent.
     *
     * @return array<int, object>
     */
    public function middleware(?object $notifiable = null, ?string $channel = null): array
    {
        return $this->siteId === null ? [] : [new WithinSite($this->siteId)];
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 20];
    }

    /**
     * Sent only while the lead and its form can still be read in this website (RLS + the site scope), and
     * only to the addresses the website may mail now (NotifyRecipients::narrow: on the free trial, verified
     * emails of its members), the plan read here, at send time. Checked inside the website the notice was
     * built for (NotifyRecipients::within): no website, or another one, sends nothing.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $recipients = app(NotifyRecipients::class);

        return $recipients->within($this->siteId, fn (): bool => $this->lead() !== null && $this->leadForm() !== null
            && $recipients->narrow($notifiable));
    }

    /**
     * A mail that failed for good (or could not be queued: SubmitForm calls this) shows in the
     * website's «Thư gần đây». Runs outside the website's context, so it enters it.
     */
    public function failed(Throwable $e): void
    {
        if ($this->siteId === null) {
            return;
        }

        // only the addresses the mail was going to (on the trial, the website's verified members: narrow());
        // none left, no mail was going out and nothing is recorded
        $record = function () use ($e): void {
            $to = app(NotifyRecipients::class)->allowed($this->recipients);
            if ($to === [] && $this->recipients !== []) {
                return;
            }
            app(MailFailureRecorder::class)->mailFailed(self::class, $e, $to);
        };

        try {
            $current = app(CurrentSite::class);
            if ($current->hasId() && $current->id() === $this->siteId) {
                $record();
            } elseif (! $current->hasId()) {
                app(Tenancy::class)->enter($this->siteId, $record);
            }
        } catch (Throwable $failure) {
            report($failure);
        }
    }

    /**
     * The queued payload: ids, never the lead's content (the models are read again by the worker).
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        /** @var array<string, mixed> $data */
        $data = get_object_vars($this);
        unset($data['submission'], $data['form']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        foreach ($data as $property => $value) {
            $this->{$property} = $value;
        }
        $this->submission = null;
        $this->form = null;
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The worker's mail config is the platform's until the website's own mailer is applied.
        app(TenantMailConfigurator::class)->apply();

        $submission = $this->lead();
        $formName = $this->localizedFormName();

        $mail = (new MailMessage)
            ->subject(__('forms.lead_email_subject', ['form' => $formName]))
            ->greeting(__('rbac.invitation.mail_greeting'))
            ->line(__('forms.lead_email_intro', ['form' => MailText::plain($formName)]));

        // Reply-To the lead's own address, so a recipient can reply straight to the customer
        // (the From is the platform/tenant sender, which a reply would otherwise hit).
        $email = $submission?->email;
        if (is_string($email) && $email !== '') {
            $mail->replyTo($email, Cast::string($submission->name));
        }

        foreach ($this->leadLines() as $line) {
            // What a visitor typed is shown as typed — never as a link, an image or a heading; a site's
            // field label is the site's own text, so it is kept plain too.
            $mail->line('**'.MailText::plain($line['label']).':** '.MailText::plain($line['value']));
        }

        if ($this->files > 0) {
            $mail->line(trans_choice('forms.lead_email_files', $this->files, ['count' => $this->files]));
        }

        if ($this->leadUrl !== null) {
            $mail->action(__('forms.lead_email_open'), $this->leadUrl);
        }

        return $mail->line(__('forms.lead_email_outro'));
    }

    private function lead(): ?FormSubmission
    {
        return $this->submission ??= FormSubmission::query()->find($this->submissionId);
    }

    private function leadForm(): ?Form
    {
        return $this->form ??= Form::query()->find($this->formId);
    }

    private function localizedFormName(): string
    {
        $form = $this->leadForm();

        return ($form === null ? '' : FormDraft::text($form->name, app()->getLocale())) ?: __('forms.lead_default_name');
    }

    /**
     * Label → value for every answer the visitor gave, in the form's order, skipping empties. A
     * ticked consent box is evidence kept on the lead's page, not something to act on, so it is left
     * out of the email.
     *
     * @return list<array{label: string, value: string}>
     */
    private function leadLines(): array
    {
        $form = $this->leadForm();
        $submission = $this->lead();
        if ($form === null || $submission === null) {
            return [];
        }
        $answers = LeadAnswers::for($form, Cast::arr($submission->data), app()->getLocale());

        return array_values(array_map(
            static fn (array $answer): array => ['label' => $answer['label'], 'value' => $answer['value']],
            array_filter($answers, static fn (array $answer): bool => ! $answer['ticked']),
        ));
    }
}
