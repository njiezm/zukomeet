/*
 * ZUKO Meet : flou d'arrière-plan, entièrement dans le navigateur.
 *
 * 1. Flou du système quand la caméra le propose (contrainte « backgroundBlur » de getCapabilities(),
 *    Chrome sur certains appareils) : rien à calculer, la caméra envoie déjà une image floutée.
 * 2. Sinon, découpage de la personne (MediaPipe « selfie segmentation », fichiers servis par ZUKO Meet
 *    depuis /vendor/mediapipe, aucun service extérieur : l'image ne quitte jamais l'appareil) :
 *    image réduite à 256 × 144 pour le découpage, fond flouté et personne nette dessinés sur un canevas,
 *    dont la piste vidéo (captureStream) remplace la caméra dans les connexions.
 *
 * 3. Image d'arrière-plan à la place du flou (même découpage, toujours sur le canevas) : choisie avec
 *    ZukoEffects.setBackground({ type: 'image', image }), changée en direct sans relancer la caméra.
 *    L'image reste sur l'appareil.
 *
 * Usage : ZukoEffects.support(track) → { available, native, reason } ;
 *         await ZukoEffects.blur(track, { onTrouble }) → { kind, track, source, stop() } ;
 *         ZukoEffects.setBackground({ type: 'blur' } | { type: 'image', image }) ; ZukoEffects.imagesSupported().
 */
(() => {
    'use strict';

    const BASE = (document.currentScript?.dataset.base || '/vendor/mediapipe/').replace(/\/?$/, '/');
    const SEG_W = 256;
    const SEG_H = 144;
    const OUT_MAX_W = 960;
    const FPS = 24;
    // Temps moyen par image au-delà duquel l'appareil n'y arrive pas (ms), et durée tolérée (images).
    const SLOW_MS = 70;
    const SLOW_FRAMES = FPS * 4;

    /* WebAssembly avec instructions SIMD : seule version du moteur fournie (voir vendor/mediapipe/README.txt). */
    function simd() {
        try {
            return WebAssembly.validate(new Uint8Array([0, 97, 115, 109, 1, 0, 0, 0, 1, 5, 1, 96, 0, 1, 123, 3, 2, 1, 0, 10, 10, 1, 8, 0, 65, 0, 253, 15, 253, 98, 11]));
        } catch (e) {
            return false;
        }
    }

    /** La caméra sait flouter elle-même, et on peut l'activer ou la couper. */
    function nativeBlur(track) {
        try {
            const values = track?.getCapabilities?.().backgroundBlur;
            return Array.isArray(values) && values.includes(true) && values.includes(false);
        } catch (e) {
            return false;
        }
    }

    function canvasBlur() {
        return typeof WebAssembly === 'object' && simd() && !!window.Worker
            && typeof HTMLCanvasElement !== 'undefined' && !!HTMLCanvasElement.prototype.captureStream;
    }

    /* Arrière-plan voulu : flou (par défaut) ou image, dessinée en « cover » et gardée prête à la bonne taille. */
    let background = { type: 'blur' };
    let backdropCache = null;

    function setBackground(bg) {
        background = bg && bg.type === 'image' && bg.image ? { type: 'image', image: bg.image } : { type: 'blur' };
        backdropCache = null;
    }

    function backdrop(W, H) {
        if (background.type !== 'image') return null;
        const img = background.image;
        if (backdropCache && backdropCache.image === img && backdropCache.w === W && backdropCache.h === H) return backdropCache.canvas;
        const iw = img.naturalWidth || img.width;
        const ih = img.naturalHeight || img.height;
        if (!iw || !ih) return null;
        const [c, x] = canvas(W, H);
        const s = Math.max(W / iw, H / ih);
        x.drawImage(img, (W - iw * s) / 2, (H - ih * s) / 2, iw * s, ih * s);
        backdropCache = { image: img, w: W, h: H, canvas: c };
        return c;
    }

    function support(track) {
        if (background.type === 'image') {
            return canvasBlur() ? { available: true, native: false, reason: '' }
                : { available: false, native: false, reason: 'Les images d\'arrière-plan ne sont pas disponibles dans ce navigateur. Essayez Chrome, Edge ou Firefox récents sur ordinateur.' };
        }
        if (nativeBlur(track)) return { available: true, native: true, reason: '' };
        if (canvasBlur()) return { available: true, native: false, reason: '' };
        return { available: false, native: false, reason: 'Le flou d\'arrière-plan n\'est pas disponible dans ce navigateur. Essayez Chrome, Edge ou Firefox récents sur ordinateur.' };
    }

    async function createSegmenter() {
        const vision = await import(BASE + 'vision_bundle.mjs');
        return vision.ImageSegmenter.createFromOptions({
            wasmLoaderPath: BASE + 'wasm/vision_wasm_internal.js',
            wasmBinaryPath: BASE + 'wasm/vision_wasm_internal.wasm',
        }, {
            baseOptions: { modelAssetPath: BASE + 'models/selfie_segmenter_landscape.tflite', delegate: 'CPU' },
            runningMode: 'VIDEO',
            outputCategoryMask: false,
            outputConfidenceMasks: true,
        });
    }

    /* Horloge dans un Worker : continue à battre quand l'onglet passe en arrière-plan. */
    function ticker(ms, run) {
        const url = URL.createObjectURL(new Blob(['let t=null;onmessage=(e)=>{clearInterval(t);if(e.data>0)t=setInterval(()=>postMessage(0),e.data);};'], { type: 'text/javascript' }));
        const worker = new Worker(url);
        URL.revokeObjectURL(url);
        worker.onmessage = run;
        worker.postMessage(ms);
        return () => { worker.postMessage(0); worker.terminate(); };
    }

    function canvas(w, h, options) {
        const c = document.createElement('canvas');
        c.width = w;
        c.height = h;
        return [c, c.getContext('2d', options)];
    }

    async function canvasPipeline(source, onTrouble) {
        const segmenter = await createSegmenter();
        const video = document.createElement('video');
        video.muted = true;
        video.playsInline = true;
        video.srcObject = new MediaStream([source]);
        try {
            await video.play();
        } catch (e) {
            segmenter.close();
            throw e;
        }
        if (!video.videoWidth) await new Promise((r) => { video.onloadedmetadata = r; setTimeout(r, 1500); });

        const settings = source.getSettings();
        const w0 = video.videoWidth || settings.width || 640;
        const h0 = video.videoHeight || settings.height || 360;
        const scale = Math.min(1, OUT_MAX_W / w0);
        const W = Math.max(2, Math.round((w0 * scale) / 2) * 2);
        const H = Math.max(2, Math.round((h0 * scale) / 2) * 2);

        const [out, ctx] = canvas(W, H, { alpha: false });
        const [small, sctx] = canvas(SEG_W, SEG_H, { willReadFrequently: true });
        const [mask, mctx] = canvas(SEG_W, SEG_H);
        const [person, pctx] = canvas(W, H);
        const [tiny, tctx] = canvas(Math.max(16, Math.round(W / 20)), Math.max(9, Math.round(H / 20)));
        const maskData = mctx.createImageData(SEG_W, SEG_H);
        for (let i = 0; i < maskData.data.length; i += 4) { maskData.data[i] = 255; maskData.data[i + 1] = 255; maskData.data[i + 2] = 255; }
        ctx.filter = 'blur(2px)';
        const filterOk = ctx.filter === 'blur(2px)';
        ctx.filter = 'none';
        ctx.fillStyle = '#18263b';
        ctx.fillRect(0, 0, W, H);

        const stream = out.captureStream(FPS);
        const track = stream.getVideoTracks()[0];
        if ('contentHint' in track) track.contentHint = 'motion';

        let running = true;
        let lastTs = 0;
        let cost = 0;
        let slowFrames = 0;
        let skip = false;

        const draw = () => {
            if (!running || video.readyState < 2) return;
            const t0 = performance.now();
            // Appareil un peu juste : le découpage ne se fait qu'une image sur deux (on garde le précédent).
            skip = cost > 30 ? !skip : false;
            if (!skip) {
                sctx.drawImage(video, 0, 0, SEG_W, SEG_H);
                const ts = Math.max(lastTs + 1, Math.round(t0));
                lastTs = ts;
                segmenter.segmentForVideo(small, ts, (result) => {
                    const masks = result.confidenceMasks || [];
                    const m = masks.length > 1 ? masks[1] : masks[0];
                    if (!m) return;
                    const values = m.getAsFloat32Array();
                    const px = maskData.data;
                    for (let i = 0, j = 3; i < values.length; i++, j += 4) {
                        // Bord adouci : en dessous de 0,25 c'est du fond, au-dessus de 0,75 c'est la personne.
                        const v = (values[i] - 0.25) * 2;
                        px[j] = v <= 0 ? 0 : v >= 1 ? 255 : v * 255;
                    }
                });
                mctx.putImageData(maskData, 0, 0);
            }
            // Personne nette : l'image, gardée seulement là où le masque est opaque.
            pctx.globalCompositeOperation = 'copy';
            pctx.drawImage(video, 0, 0, W, H);
            pctx.globalCompositeOperation = 'destination-in';
            pctx.imageSmoothingEnabled = true;
            pctx.drawImage(mask, 0, 0, W, H);
            // Fond : image choisie, ou image floutée (filtre du canevas, ou réduction puis agrandissement si le navigateur ne l'a pas).
            const back = backdrop(W, H);
            if (back) {
                ctx.drawImage(back, 0, 0);
            } else if (filterOk) {
                ctx.filter = 'blur(14px)';
                ctx.drawImage(video, -20, -20, W + 40, H + 40);
                ctx.filter = 'none';
            } else {
                tctx.drawImage(video, 0, 0, tiny.width, tiny.height);
                ctx.imageSmoothingEnabled = true;
                ctx.drawImage(tiny, 0, 0, W, H);
            }
            ctx.drawImage(person, 0, 0);

            const spent = performance.now() - t0;
            cost = cost ? cost * 0.9 + spent * 0.1 : spent;
            slowFrames = cost > SLOW_MS ? slowFrames + 1 : 0;
            if (slowFrames > SLOW_FRAMES) {
                slowFrames = 0;
                onTrouble?.('slow');
            }
        };

        const stopTicker = ticker(Math.round(1000 / FPS), () => {
            try { draw(); } catch (e) { console.warn('ZUKO Meet : flou interrompu', e); onTrouble?.('error'); }
        });

        return {
            kind: 'canvas',
            track,
            source,
            stop() {
                if (!running) return;
                running = false;
                stopTicker();
                track.stop();
                video.pause();
                video.srcObject = null;
                try { segmenter.close(); } catch (e) { /* déjà fermé */ }
            },
        };
    }

    async function blur(source, { onTrouble } = {}) {
        if (!source || source.readyState === 'ended') throw new Error('Caméra arrêtée');
        if (background.type !== 'image' && nativeBlur(source)) {
            await source.applyConstraints({ backgroundBlur: true });
            return {
                kind: 'native',
                track: source,
                source,
                stop() { if (source.readyState === 'live') source.applyConstraints({ backgroundBlur: false }).catch(() => {}); },
            };
        }
        if (!canvasBlur()) throw new Error('Flou indisponible');
        return canvasPipeline(source, onTrouble);
    }

    window.ZukoEffects = { support, blur, setBackground, imagesSupported: canvasBlur, background: () => background.type };
})();
