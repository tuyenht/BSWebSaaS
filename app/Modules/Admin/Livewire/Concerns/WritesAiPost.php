<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

/**
 * The draft step of the writing panel: stopping, and going on after a stop or a fault. Each names the draft
 * and the run the person was shown; AiPostDrafts asks who may and what is left of the words.
 */
trait WritesAiPost
{
    public function stop(): void
    {
        if ($this->seen !== null) {
            $this->take($this->drafts()->stop($this->user(), $this->seen['ulid'], $this->seen['run']));
        }
    }

    /** «Thử lại» and «Viết tiếp»: at the first step not done, the outline too. */
    public function goOn(): void
    {
        if ($this->seen !== null) {
            $this->take($this->drafts()->resume($this->user(), $this->seen['ulid'], $this->seen['run']));
        }
    }
}
