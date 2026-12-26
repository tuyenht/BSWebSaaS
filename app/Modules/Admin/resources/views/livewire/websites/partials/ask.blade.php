{{-- The page asks again by itself every $every ms, and on coming back to the tab; never while it is hidden or offline, never twice at once. --}}
<span hidden wire:key="nw-ask-{{ $every }}" data-nw-ask="{{ $every }}"
      x-data="{
          asked: Date.now(), busy: false, timer: null,
          init() { this.timer = setInterval(() => this.ask(), Math.min({{ $every }}, 5000)) },
          destroy() { clearInterval(this.timer) },
          ask() {
              if (this.busy || document.hidden || ! navigator.onLine || Date.now() - this.asked < {{ $every }} - 100) { return }
              this.busy = true;
              const done = () => { this.busy = false; this.asked = Date.now() };
              this.$wire.look().then(done, done);
          },
      }" x-on:visibilitychange.document="ask()" x-on:online.window="ask()"></span>
