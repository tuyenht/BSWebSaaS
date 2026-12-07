// Passkeys in the browser (WebAuthn), for «Tài khoản của tôi» › «Bảo mật» (add one) and the second
// sign-in step (prove one). The server makes the options and checks every answer
// (Identity\Passkeys\PasskeyService); this file only talks to the browser. The account card loads it
// through the shared lazy loader (admin-lazy.js, part `bsPasskey`); a sign-in screen can import the
// named exports. Nothing here opens a browser prompt by itself: createPasskey()/getPasskey() run only
// when the page asks. `node --test tests/js/admin-passkey.test.mjs`.

/** base64url (no padding, as the server writes ids and challenges) → ArrayBuffer. */
export function fromB64url(text) {
    const b64 = String(text).replace(/-/g, '+').replace(/_/g, '/');
    const bin = atob(b64 + '='.repeat((4 - (b64.length % 4)) % 4));
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) {
        bytes[i] = bin.charCodeAt(i);
    }
    return bytes.buffer;
}

/** ArrayBuffer or a view of one → base64url without padding. */
export function toB64url(data) {
    const bytes = data instanceof ArrayBuffer ? new Uint8Array(data) : new Uint8Array(data.buffer, data.byteOffset, data.byteLength);
    let bin = '';
    for (const b of bytes) {
        bin += String.fromCharCode(b);
    }
    return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/** Whether this browser can make and use passkeys at all. */
export function supported(w = globalThis) {
    return !!(w && w.PublicKeyCredential && w.navigator && w.navigator.credentials
        && typeof w.navigator.credentials.create === 'function' && typeof w.navigator.credentials.get === 'function');
}

const descriptors = (list) => (Array.isArray(list) ? list.map((d) => ({ ...d, id: fromB64url(d.id) })) : undefined);
const parsed = (json) => (typeof json === 'string' ? JSON.parse(json) : json);

/** The server's options for navigator.credentials.create(), with the browser's own parser when it has one. */
export function creationOptions(json, PKC = globalThis.PublicKeyCredential) {
    const o = parsed(json);
    if (PKC && typeof PKC.parseCreationOptionsFromJSON === 'function') {
        return PKC.parseCreationOptionsFromJSON(o);
    }
    const out = { ...o, challenge: fromB64url(o.challenge), user: { ...o.user, id: fromB64url(o.user.id) } };
    const exclude = descriptors(o.excludeCredentials);
    if (exclude) {
        out.excludeCredentials = exclude;
    }
    return out;
}

/** The server's options for navigator.credentials.get(), with the browser's own parser when it has one. */
export function requestOptions(json, PKC = globalThis.PublicKeyCredential) {
    const o = parsed(json);
    if (PKC && typeof PKC.parseRequestOptionsFromJSON === 'function') {
        return PKC.parseRequestOptionsFromJSON(o);
    }
    const out = { ...o, challenge: fromB64url(o.challenge) };
    const allow = descriptors(o.allowCredentials);
    if (allow) {
        out.allowCredentials = allow;
    }
    return out;
}

/** The browser's answer as the JSON the server reads: toJSON() when the browser has it, else built by hand. */
export function credentialJson(cred) {
    if (typeof cred.toJSON === 'function') {
        try {
            return JSON.stringify(cred.toJSON());
        } catch {
            // a password manager's stand-in object without a working toJSON(): built by hand below
        }
    }
    const r = cred.response;
    const response = { clientDataJSON: toB64url(r.clientDataJSON) };
    if (r.attestationObject) {
        response.attestationObject = toB64url(r.attestationObject);
        if (typeof r.getTransports === 'function') {
            response.transports = r.getTransports();
        }
    } else {
        response.authenticatorData = toB64url(r.authenticatorData);
        response.signature = toB64url(r.signature);
        if (r.userHandle) {
            response.userHandle = toB64url(r.userHandle);
        }
    }
    return JSON.stringify({
        id: cred.id,
        rawId: toB64url(cred.rawId),
        type: cred.type,
        authenticatorAttachment: cred.authenticatorAttachment ?? undefined,
        clientExtensionResults: typeof cred.getClientExtensionResults === 'function' ? cred.getClientExtensionResults() : {},
        response,
    });
}

/**
 * Why a prompt ended without a passkey: 'cancel' (the member closed it, or let it time out, or the page
 * aborted it), 'exists' (this device already holds one of the excluded passkeys), else 'failed'.
 */
export function errorKind(error) {
    const name = error && error.name;
    if (name === 'NotAllowedError' || name === 'AbortError') {
        return 'cancel';
    }
    return name === 'InvalidStateError' ? 'exists' : 'failed';
}

async function ask(kind, json, { signal, w = globalThis } = {}) {
    if (!supported(w)) {
        return { ok: false, error: 'unsupported' };
    }
    try {
        const publicKey = kind === 'create' ? creationOptions(json, w.PublicKeyCredential) : requestOptions(json, w.PublicKeyCredential);
        const cred = await w.navigator.credentials[kind]({ publicKey, signal });
        return cred ? { ok: true, response: credentialJson(cred) } : { ok: false, error: 'cancel' };
    } catch (error) {
        return { ok: false, error: errorKind(error) };
    }
}

/** Makes a passkey from registration options (JSON): { ok: true, response } or { ok: false, error }. */
export function createPasskey(json, options) {
    return ask('create', json, options);
}

/** Proves a passkey for sign-in options (JSON): { ok: true, response } or { ok: false, error }. */
export function getPasskey(json, options) {
    return ask('get', json, options);
}

/** Tells the member's provider which passkeys this host still accepts (after a removal); false when the browser cannot. */
export async function signalAllAccepted(accepted, w = globalThis) {
    const PKC = w && w.PublicKeyCredential;
    if (!accepted || !PKC || typeof PKC.signalAllAcceptedCredentials !== 'function') {
        return false;
    }
    try {
        await PKC.signalAllAcceptedCredentials({
            rpId: accepted.rpId,
            userId: accepted.userId,
            allAcceptedCredentialIds: accepted.allAcceptedCredentialIds || [],
        });
        return true;
    } catch {
        return false;
    }
}

/** Tells the member's provider this host knows no such passkey (sign-in step); false when the browser cannot. */
export async function signalUnknown(unknown, w = globalThis) {
    const PKC = w && w.PublicKeyCredential;
    if (!unknown || !PKC || typeof PKC.signalUnknownCredential !== 'function') {
        return false;
    }
    try {
        await PKC.signalUnknownCredential({ rpId: unknown.rpId, credentialId: unknown.credentialId });
        return true;
    } catch {
        return false;
    }
}

/**
 * The account card's part (Alpine): says once when the browser makes no passkeys ($pkUnsupported),
 * runs the prompt the server asks for and hands the answer back (passkeyCreated / passkeyFailed);
 * a prompt the dialog closed is aborted and its answer dropped.
 */
export function bsPasskey() {
    return {
        ctl: null,
        init() {
            if (!supported() && !this.$wire.pkUnsupported) {
                this.$wire.$set('pkUnsupported', true);
            }
        },
        async create(options) {
            this.abort();
            const ctl = new AbortController();
            this.ctl = ctl;
            const result = await createPasskey(options, { signal: ctl.signal });
            if (this.ctl !== ctl) {
                return;
            }
            this.ctl = null;
            if (result.ok) {
                this.$wire.passkeyCreated(result.response);
            } else {
                this.$wire.passkeyFailed(result.error === 'exists' ? 'exists' : 'cancel');
            }
        },
        abort() {
            const ctl = this.ctl;
            this.ctl = null;
            if (ctl) {
                ctl.abort();
            }
        },
        signal(accepted) {
            signalAllAccepted(accepted);
        },
        destroy() {
            this.abort();
        },
    };
}

if (typeof window !== 'undefined' && window.Alpine) {
    window.Alpine.data('bsPasskey', bsPasskey);
}
