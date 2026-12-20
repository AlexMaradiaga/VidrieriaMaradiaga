import axios from 'axios';
import { http } from '@inertiajs/vue3';
import type { Page } from '@inertiajs/core';

interface Envelope {
    iv: string;
    ciphertext: string;
}

function decode(value: string) {
    return Uint8Array.from(atob(value), character => character.charCodeAt(0));
}

async function decrypt(envelope: Envelope, encodedKey: string) {
    const key = await crypto.subtle.importKey('raw', decode(encodedKey), 'AES-GCM', false, ['decrypt']);
    const payload = await crypto.subtle.decrypt(
        { name: 'AES-GCM', iv: decode(envelope.iv) },
        key,
        decode(envelope.ciphertext),
    );
    return new TextDecoder().decode(payload);
}

export async function installPrivateResponses(): Promise<Page | undefined> {
    http.onResponse(async response => {
        if (response.headers['x-vidrieria-encrypted'] === '1') {
            return {
                ...response,
                data: await decrypt(JSON.parse(response.data), response.headers['x-vidrieria-response-key']),
            };
        }
        return response;
    });

    const root = document.getElementById('app');
    const initialPage = root?.dataset.encryptedPage;
    if (!initialPage) return undefined;

    const envelope = JSON.parse(initialPage);
    const response = await axios.post('/_k', { ticket: envelope.ticket });
    const page = JSON.parse(await decrypt(envelope, response.headers['x-vidrieria-response-key']));
    root?.removeAttribute('data-encrypted-page');

    return page;
}
