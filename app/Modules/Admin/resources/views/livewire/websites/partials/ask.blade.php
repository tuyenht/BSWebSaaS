{{-- The page asks again by itself every $every ms, and on coming back to the tab; never while it is hidden or offline, never twice at once, and no more than $most times when that is given. --}}
<span hidden wire:key="nw-ask-{{ $every }}-{{ $most ?? 0 }}" data-nw-ask="{{ $every }}" data-nw-ask-most="{{ $most ?? '' }}"
      x-data="{
          asked: Date.now(), busy: false, timer: null, left: {{ $most ?? 'Infinity' }},
          init() { this.timer = setInterval(() => this.ask(), Math.min({{ $every }}, 5000)) },
          destroy() { clearInterval(this.timer) },
          ask() {
              if (this.busy || this.left < 1 || document.hidden || window.bsNetOff?.() || Date.now() - this.asked < {{ $every }} - 100) { return }
              this.busy = true;
              this.left--;
              const done = () => { this.busy = false; this.asked = Date.now() };
              this.$wire.look().then(done, done);
          },
      }" x-on:visibilitychange.document="ask()" x-on:bs-net-on.window="ask()"></span>
