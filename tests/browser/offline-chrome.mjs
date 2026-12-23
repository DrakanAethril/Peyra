/*
 * A headless Chrome without a network, driven through the DevTools protocol by plain Node (22 or later), as
 * bin/shot is: opens a page of the disk, keeps every address it asks for and every error it raises.
 * PEYRA_SHOT_CHROME names another binary; on Linux the usual names are tried.
 */
import { spawn, spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

function binary() {
    const known = [process.env.PEYRA_SHOT_CHROME, '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', 'google-chrome', 'chromium'].filter(Boolean);

    return known.find((name) => spawnSync(name, ['--version'], { stdio: 'ignore' }).status === 0) ?? known[0];
}

export async function offlineChrome({ width = 1366, height = 768 } = {}) {
    const profile = mkdtempSync(join(tmpdir(), 'peyra-browser-'));
    // Port 0: Chrome picks a free one and writes it down; --no-sandbox is for a CI runner's user namespaces.
    const chrome = spawn(binary(), ['--headless=new', '--disable-gpu', '--hide-scrollbars', '--no-first-run', '--no-default-browser-check', ...(process.env.CI ? ['--no-sandbox'] : []),
        `--user-data-dir=${profile}`, '--remote-debugging-port=0', `--window-size=${width},${height}`, 'about:blank'], { stdio: ['ignore', 'ignore', 'pipe'] });
    const port = await new Promise((done, reject) => {
        let said = '';
        chrome.on('error', reject);
        chrome.on('exit', () => reject(new Error(`Chrome stopped: ${said}`)));
        chrome.stderr.on('data', (chunk) => {
            said += chunk;
            const found = /DevTools listening on ws:\/\/[^:]+:(\d+)/.exec(said);
            found && done(Number(found[1]));
        });
        setTimeout(() => reject(new Error(`Chrome did not start: ${said}`)), 30000).unref();
    });
    const page = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find((target) => target.type === 'page');
    const socket = new WebSocket(page.webSocketDebuggerUrl);
    await new Promise((done) => socket.addEventListener('open', done, { once: true }));

    let next = 0;
    const pending = new Map();
    const requests = [];
    const errors = [];
    socket.addEventListener('message', ({ data }) => {
        const message = JSON.parse(data);
        if (message.id) {
            const { done, reject } = pending.get(message.id);
            pending.delete(message.id);
            message.error ? reject(new Error(message.error.message)) : done(message.result);
        } else if (message.method === 'Network.requestWillBeSent') {
            requests.push(message.params.request.url);
        } else if (message.method === 'Runtime.exceptionThrown') {
            errors.push(message.params.exceptionDetails.exception?.description ?? message.params.exceptionDetails.text);
        } else if (message.method === 'Log.entryAdded' && message.params.entry.level === 'error') {
            errors.push(`${message.params.entry.text} ${message.params.entry.url ?? ''}`);
        }
    });
    const send = (method, params = {}) => new Promise((done, reject) => {
        pending.set(++next, { done, reject });
        socket.send(JSON.stringify({ id: next, method, params }));
    });
    for (const domain of ['Page', 'Runtime', 'Log', 'Network']) {
        await send(`${domain}.enable`);
    }
    await send('Network.emulateNetworkConditions', { offline: true, latency: 0, downloadThroughput: 0, uploadThroughput: 0 });
    await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });

    const evaluate = async (expression) => {
        const { result, exceptionDetails } = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
        if (exceptionDetails) {
            throw new Error(exceptionDetails.exception?.description ?? exceptionDetails.text);
        }

        return result.value;
    };

    return {
        requests,
        errors,
        send,
        evaluate,
        sleep,
        open: (url) => send('Page.navigate', { url }),
        /** Waits until an expression is true in the page. */
        async until(expression, timeout = 20000) {
            for (const end = Date.now() + timeout; Date.now() < end; await sleep(25)) {
                if (await evaluate(`Boolean(${expression})`).catch(() => false)) {
                    return;
                }
            }
            throw new Error(`Never true: ${expression}\n${errors.join('\n')}`);
        },
        async shot(path) {
            writeFileSync(path, Buffer.from((await send('Page.captureScreenshot', { format: 'png' })).data, 'base64'));
        },
        async close() {
            chrome.removeAllListeners('exit');
            const gone = null !== chrome.exitCode || null !== chrome.signalCode ? Promise.resolve() : new Promise((done) => chrome.on('exit', done));
            // Asked to close, Chrome also ends its helper processes, which still write the profile once it is killed.
            send('Browser.close').catch(() => {});
            if (await Promise.race([gone.then(() => false), new Promise((done) => setTimeout(() => done(true), 5000).unref())])) {
                chrome.kill('SIGKILL');
                await gone;
            }
            for (const end = Date.now() + 10000; ; await sleep(200)) {
                try {
                    rmSync(profile, { recursive: true, force: true });

                    return;
                } catch (error) {
                    // What the page did is already checked: a temporary folder left behind is said, never a failure.
                    if (Date.now() >= end) {
                        console.warn(`Temporary profile not deleted: ${profile} (${error.code})`);

                        return;
                    }
                }
            }
        },
    };
}
