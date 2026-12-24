// The strip above the page, post and product editors' forms (Alpine.data 'bsEditPresence', started by the
// shared lazy loader): «… đang sửa bài này» while somebody else has the item open, «… vừa lưu bài này» once
// a save here would stop at the question «… vừa được … lưu lúc …». The second one wins. A product's beat
// answers no mark, so its strip only says who is there.
//
// - Who is there comes with every beat (admin-edit-presence.js). Of several, the first who came is named
//   and the others are counted.
// - Who saved: a beat also answers a mark of what is stored. When it is not the mark this form was loaded
//   with ($wire.storedMark), the form's own comparison is asked, once per mark: a status change moves the
//   mark too, and is no reason for the words. Not while a request of this form is on its way (it may be its
//   own save, which changes both marks): the next beat looks again. Nobody pressed anything for it, so when
//   it fails no error page opens over the form; an expired page (419) is left to the session's own guard.
// - This form's save, and «Lấy bản mới», bring a new storedMark: what was said about the older one goes.
// - The words are kept as two strings, so a beat that changes nothing writes nothing and nothing is read
//   out again. Names go in as text (x-text).

import { editPresence } from './admin-edit-presence.js';

/** `:name`, `:n` and `:time` filled in one pass, so a name that holds one of them is left as it is. */
export function fill(words, values) {
    return words.replace(/:(name|time|n)/g, (_, key) => values[key]);
}

/** «10:42» of an ISO time that is already in the website's own zone. */
export function clock(iso) {
    return String(iso).slice(11, 16);
}

/**
 * @param {{ name: string, since: string }[]} others
 * @param {{ name: string|null, time: string }|null} saved
 * @param {Record<string, string>} words
 * @returns {{ head: string, sub: string }} two empty strings when there is nothing to say
 */
export function stripWords(others, saved, words) {
    if (saved) {
        return saved.name
            ? { head: fill(words.saved, saved), sub: fill(words.savedSub, saved) }
            : { head: fill(words.savedAnon, saved), sub: words.savedAnonSub };
    }
    if (others.length) {
        const more = others.length - 1;
        const first = { name: others[0].name, time: clock(others[0].since), n: String(more) };
        const here = more === 0 ? words.here : (more === 1 ? words.hereOneMore : words.hereMore);

        return { head: fill(here, first), sub: fill(words.hereSub, first) };
    }

    return { head: '', sub: '' };
}

/** Whether the request this message goes in carries the strip's own question and nothing else. */
function onlyAsks(message) {
    const actions = [...(message.request?.messages ?? [message])].flatMap((each) => [...(each.actions ?? [])]);

    return actions.length > 0 && actions.every((action) => action.name === 'savedByAnother');
}

/** @param {{ kind?: 'entry'|'product', beatUrl: string, leaveUrl: string, ulid: string, words: Record<string, string> }} cfg */
export function editPresenceStrip(cfg) {
    const kind = cfg.kind ?? 'entry';
    const running = new Set(); // this form's requests on their way
    let editor = null;
    let offIntercept = null;
    let others = [];
    let saved = null;
    let asked = null; // the mark last asked about
    let gone = false;

    return {
        head: '',
        sub: '',

        init() {
            const id = this.$wire.$id;
            offIntercept = window.Livewire?.interceptMessage?.(({ message, onError, onFinish }) => {
                if (message?.component?.id !== id) {
                    return;
                }
                running.add(message);
                onFinish(() => running.delete(message));
                onError(({ response, preventDefault }) => {
                    if (response?.status !== 419 && onlyAsks(message)) {
                        preventDefault();
                    }
                });
            });
            // only an entry's form has a mark: asking $wire for one it has not would call the server
            if (kind === 'entry') {
                this.$watch('$wire.storedMark', () => {
                    saved = null;
                    asked = null;
                    this.say();
                });
            }
            editor = editPresence({
                beatUrl: cfg.beatUrl,
                leaveUrl: cfg.leaveUrl,
                kind,
                ulid: cfg.ulid,
                onOthers: (list, mark) => this.hear(list, mark),
            });
        },

        // the editor goes without the page going (wire:navigate), or can no longer save
        destroy() {
            gone = true;
            editor?.stop();
            offIntercept?.();
        },

        hear(list, mark) {
            if (gone) {
                return;
            }
            others = list;
            if (mark === null) { // refused: nothing about this entry is the member's to see any more
                saved = null;
                asked = null;
            } else if (running.size === 0) {
                if (mark === this.$wire.storedMark) {
                    saved = null;
                    asked = null;
                } else if (mark !== asked) {
                    asked = mark;
                    this.ask(mark);
                }
            }
            this.say();
        },

        async ask(mark) {
            // an answer counts while its mark is still the last one asked about, and this form has not saved since
            const current = () => !gone && asked === mark;
            try {
                const answer = await this.$wire.savedByAnother();
                if (current()) {
                    saved = answer ?? null;
                    this.say();
                }
            } catch (error) {
                // never reached the server, or it failed there: the next beat asks again. Refused: not again for this mark.
                const status = error?.status ?? null;
                if (current() && (status === null || status >= 500)) {
                    asked = null;
                }
            }
        },

        say() {
            const { head, sub } = stripWords(others, saved, cfg.words);
            this.head = head;
            this.sub = sub;
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsEditPresence', editPresenceStrip);
}
