import { describe, expect, it, vi } from 'vitest';
import { BrowserFlorenceProvider } from '../../assets/generate';
import type { TranslationResult } from '../../assets/translate';

function provider(translation: TranslationResult, fallback: 'empty' | 'english' = 'empty') {
    const captioner = { caption: vi.fn(async () => ({ text: '<s>An image of a yellow excavator.</s>', ms: 1200 })) };
    const translator = { translate: vi.fn(async () => translation) };

    return { provider: new BrowserFlorenceProvider(captioner, translator, { maxLength: 125, fallback }), captioner, translator };
}

describe('BrowserFlorenceProvider', () => {
    it('captions, cleans and translates', async () => {
        const { provider: p, translator, captioner } = provider({ status: 'translated', text: 'žlutý bagr.' });

        await expect(p.generate('/thumbs/x.jpg', { language: 'cs' })).resolves.toEqual({
            status: 'ok',
            alt: 'Žlutý bagr',
            english: 'A yellow excavator',
            ms: 1200,
        });
        expect(captioner.caption).toHaveBeenCalledWith('/thumbs/x.jpg', undefined);
        expect(translator.translate).toHaveBeenCalledWith('A yellow excavator', 'cs');
    });

    it('passes English through', async () => {
        const { provider: p } = provider({ status: 'identity', text: 'A yellow excavator' });
        await expect(p.generate('/x', { language: 'en' })).resolves.toMatchObject({ status: 'ok', alt: 'A yellow excavator' });
    });

    it('leaves the alt empty without a translator by default', async () => {
        const { provider: p } = provider({ status: 'unavailable' });
        await expect(p.generate('/x', { language: 'cs' })).resolves.toEqual({
            status: 'untranslated',
            english: 'A yellow excavator',
            ms: 1200,
        });
    });

    it('writes English when configured', async () => {
        const { provider: p } = provider({ status: 'unavailable' }, 'english');
        await expect(p.generate('/x', { language: 'cs' })).resolves.toEqual({
            status: 'english',
            alt: 'A yellow excavator',
            english: 'A yellow excavator',
            ms: 1200,
        });
    });

    it('reports when a user gesture is needed', async () => {
        const { provider: p } = provider({ status: 'needs-gesture' });
        await expect(p.generate('/x', { language: 'cs' })).resolves.toMatchObject({ status: 'needs-gesture' });
    });

    it('uses the picked level and its length limit', async () => {
        const detailed = 'The image shows a yellow excavator on a construction site. It is digging a hole next to a pile of sand.';
        const captioner = { caption: vi.fn(async () => ({ text: detailed, ms: 3000 })) };
        const translator = { translate: vi.fn(async (text: string) => ({ status: 'identity' as const, text })) };
        const p = new BrowserFlorenceProvider(captioner, translator, {
            maxLength: 40,
            maxLengths: { '<CAPTION>': 40, '<DETAILED_CAPTION>': 80 },
            fallback: 'empty',
        });

        await expect(p.generate('/x', { language: 'en', task: '<DETAILED_CAPTION>' })).resolves.toMatchObject({
            alt: 'A yellow excavator on a construction site',
        });
        expect(captioner.caption).toHaveBeenCalledWith('/x', '<DETAILED_CAPTION>');

        await expect(p.generate('/x', { language: 'en', task: '<CAPTION>' })).resolves.toMatchObject({
            alt: 'A yellow excavator on a construction',
        });
        await expect(p.localize(detailed, 'en', '<DETAILED_CAPTION>')).resolves.toMatchObject({
            alt: 'The image shows a yellow excavator on a construction site',
        });
        await expect(p.localize(detailed, 'en', '<MORE_DETAILED_CAPTION>')).resolves.toMatchObject({
            alt: 'The image shows a yellow excavator on a',
        });
    });

    it('localize() translates an existing caption', async () => {
        const { provider: p, captioner } = provider({ status: 'translated', text: 'pes' });
        await expect(p.localize('A dog', 'cs')).resolves.toEqual({ status: 'ok', alt: 'Pes', english: 'A dog', ms: 0 });
        expect(captioner.caption).not.toHaveBeenCalled();
    });
});

describe('BrowserFlorenceProvider and repeated images', () => {
    function counting() {
        const caption = vi.fn(async (url: string) => ({ text: `caption of ${url}`, ms: 500 }));
        const translate = vi.fn(async (text: string, language: string) => ({
            status: 'translated' as const,
            text: `[${language}] ${text}`,
        }));

        return {
            caption,
            translate,
            provider: new BrowserFlorenceProvider({ caption }, { translate }, { maxLength: 125, fallback: 'empty' }),
        };
    }

    it('describes an image once for all languages', async () => {
        const { caption, translate, provider } = counting();

        const czech = await provider.generate('/thumbs/dog.jpg', { language: 'cs' });
        const german = await provider.generate('/thumbs/dog.jpg', { language: 'de' });

        expect(caption).toHaveBeenCalledTimes(1);
        expect(translate).toHaveBeenCalledTimes(2);
        expect([czech, german].map(outcome => 'alt' in outcome && outcome.alt.slice(0, 4))).toEqual(['[cs]', '[de]']);
        // No time was spent on it, so it must not count for the estimate.
        expect(german.ms).toBe(0);
    });

    it('describes it again for another level, or when the editor asks for a new text', async () => {
        const { caption, provider } = counting();

        await provider.generate('/thumbs/dog.jpg', { language: 'cs' });
        await provider.generate('/thumbs/dog.jpg', { language: 'cs', task: '<DETAILED_CAPTION>' });
        await provider.generate('/thumbs/dog.jpg', { language: 'cs', fresh: true });

        expect(caption).toHaveBeenCalledTimes(3);
    });

    it('does not remember a failure', async () => {
        const { caption, provider } = counting();
        caption.mockRejectedValueOnce(new Error('network down'));

        await expect(provider.generate('/thumbs/dog.jpg', { language: 'cs' })).rejects.toThrow('network down');
        await expect(provider.generate('/thumbs/dog.jpg', { language: 'cs' })).resolves.toMatchObject({ status: 'ok' });
    });
});
