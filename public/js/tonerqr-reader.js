/* Leitor de QR por câmera (celular) da tela de entrega do plugin tonerqr.
 * Usa o BarcodeDetector nativo quando existe; senão, jsQR (local, sem CDN).
 * Só navega para a própria tela de entrega com o código lido; nada é enviado a terceiros. */
(function () {
    'use strict';

    var root = document.getElementById('tonerqr-camera');
    if (!root) {
        return;
    }

    var video = root.querySelector('video');
    var startBtn = root.querySelector('[data-action=start]');
    var stopBtn = root.querySelector('[data-action=stop]');
    var msg = root.querySelector('[data-role=msg]');
    var deliverUrl = root.getAttribute('data-deliver-url');

    var PAYLOAD = /^\d{1,10}\.[0-9a-f]{64}\.[0-9a-f]{64}$/;
    var stream = null;
    var running = false;
    var canvas = document.createElement('canvas');
    var ctx = canvas.getContext('2d', {willReadFrequently: true});
    var detector = ('BarcodeDetector' in window) ? new BarcodeDetector({formats: ['qr_code']}) : null;

    function say(text, level) {
        msg.className = 'alert alert-' + (level || 'info') + ' mt-2 mb-0';
        msg.textContent = text;
        msg.style.display = text ? '' : 'none';
    }

    /** Aceita o código puro ou a URL do QR; devolve '' se não for um QR deste plugin. */
    function extract(text) {
        text = (text || '').trim();
        var m = text.match(/[?&]t=([^&#\s]+)/);
        if (m) {
            try {
                text = decodeURIComponent(m[1]);
            } catch (e) {
                return '';
            }
        }
        return PAYLOAD.test(text) ? text : '';
    }

    function stop() {
        running = false;
        if (stream) {
            stream.getTracks().forEach(function (t) { t.stop(); });
            stream = null;
        }
        video.srcObject = null;
        video.style.display = 'none';
        startBtn.style.display = '';
        stopBtn.style.display = 'none';
    }

    function found(text) {
        var payload = extract(text);
        if (!payload) {
            say(root.getAttribute('data-msg-foreign'), 'warning');
            return false;
        }
        stop();
        say(root.getAttribute('data-msg-found'), 'success');
        window.location.href = deliverUrl + '?t=' + encodeURIComponent(payload);
        return true;
    }

    function scanFrame() {
        if (!running) {
            return;
        }
        var next = function () { setTimeout(scanFrame, 150); };

        if (video.readyState < 2 || !video.videoWidth) {
            next();
            return;
        }

        if (detector) {
            detector.detect(video).then(function (codes) {
                if (codes.length && found(codes[0].rawValue)) {
                    return;
                }
                next();
            }).catch(next);
            return;
        }

        var scale = Math.min(1, 640 / video.videoWidth);
        canvas.width = Math.round(video.videoWidth * scale);
        canvas.height = Math.round(video.videoHeight * scale);
        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
        var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
        var code = window.jsQR ? window.jsQR(img.data, img.width, img.height, {inversionAttempts: 'dontInvert'}) : null;
        if (code && found(code.data)) {
            return;
        }
        next();
    }

    function start() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            say(root.getAttribute('data-msg-https'), 'danger');
            return;
        }
        say('');
        navigator.mediaDevices.getUserMedia({video: {facingMode: {ideal: 'environment'}}, audio: false})
            .then(function (s) {
                stream = s;
                video.setAttribute('playsinline', '');
                video.muted = true;
                video.srcObject = s;
                video.style.display = '';
                startBtn.style.display = 'none';
                stopBtn.style.display = '';
                return video.play();
            })
            .then(function () {
                running = true;
                say(root.getAttribute('data-msg-aim'), 'info');
                scanFrame();
            })
            .catch(function (err) {
                stop();
                var denied = err && (err.name === 'NotAllowedError' || err.name === 'SecurityError');
                say(root.getAttribute(denied ? 'data-msg-denied' : 'data-msg-nocamera'), 'danger');
            });
    }

    startBtn.addEventListener('click', start);
    stopBtn.addEventListener('click', stop);
    window.addEventListener('pagehide', stop);
    stopBtn.style.display = 'none';
    video.style.display = 'none';
    msg.style.display = 'none';
}());
