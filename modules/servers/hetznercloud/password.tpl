{if $rebuilt}
<div class="alert alert-success">The server is being reinstalled. It will be reachable again in a few minutes.</div>
{/if}
{if $password}
<h3>New root password</h3>
<p><code>{$password|escape}</code></p>
<p>Save it now and change it after you sign in.</p>
{else}
<p>Sign in with the SSH key that was set up for this server.</p>
{/if}
<p><a href="clientarea.php?action=productdetails&amp;id={$hcServiceId|escape}">Back to server</a></p>
