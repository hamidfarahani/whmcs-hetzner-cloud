<h3>Console</h3>
{if $hasNoVnc}
<p id="hc-console-status">Connecting&hellip;</p>
<div id="hc-console" style="height: 600px; background: #000;" data-url="{$consoleUrl|escape}" data-password="{$consolePassword|escape}"></div>
<script type="module">
{literal}
import RFB from './modules/servers/hetznercloud/novnc/core/rfb.js';

const screen = document.getElementById('hc-console');
const status = document.getElementById('hc-console-status');
const rfb = new RFB(screen, screen.dataset.url, {credentials: {password: screen.dataset.password}});
rfb.scaleViewport = true;
rfb.addEventListener('connect', () => { status.textContent = 'Connected'; rfb.focus(); });
rfb.addEventListener('disconnect', () => { status.textContent = 'Disconnected. Open the console again to reconnect.'; });
{/literal}
</script>
{else}
<p>Connect with a VNC client that supports WebSockets, such as noVNC. The address is valid for one minute.</p>
<p>Address: <code>{$consoleUrl|escape}</code></p>
<p>Password: <code>{$consolePassword|escape}</code></p>
{/if}
<p><a href="clientarea.php?action=productdetails&amp;id={$hcServiceId|escape}">Back to server</a></p>
