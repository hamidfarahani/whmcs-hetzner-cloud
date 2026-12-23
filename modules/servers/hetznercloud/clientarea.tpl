{if $error}
<div class="alert alert-warning">{$error|escape}</div>
{/if}
{if $server}
<h3>{$server.name|escape} <span class="badge badge-{if $server.status eq 'running'}success{else}secondary{/if} bg-{if $server.status eq 'running'}success{else}secondary{/if}">{$server.status|escape}</span></h3>
<table class="table table-sm text-left text-start">
    <tbody>
        <tr><th scope="row">Plan</th><td>{$server.type|escape} ({$server.architecture|escape})</td></tr>
        <tr><th scope="row">Resources</th><td>{$server.cores|escape} vCPU, {$server.memory|escape} GB RAM, {$server.disk|escape} GB disk</td></tr>
        <tr><th scope="row">Location</th><td>{$server.location|escape}</td></tr>
        <tr><th scope="row">Operating system</th><td>{$server.image|escape}</td></tr>
        <tr><th scope="row">IPv4</th><td>{if $server.ipv4}{$server.ipv4|escape}{else}None{/if}</td></tr>
        <tr><th scope="row">IPv6</th><td>{if $server.ipv6}{$server.ipv6|escape}{else}None{/if}</td></tr>
        <tr><th scope="row">Outgoing traffic</th><td>{$server.trafficOut|escape}{if $server.trafficIncluded} of {$server.trafficIncluded|escape} included ({$server.trafficPercent|escape}%){/if}</td></tr>
        <tr><th scope="row">Incoming traffic</th><td>{$server.trafficIn|escape}</td></tr>
    </tbody>
</table>

{if $server.status eq 'off'}
<form method="post" action="clientarea.php?action=productdetails" class="d-inline-block mb-2">
    <input type="hidden" name="id" value="{$hcServiceId|escape}">
    {if $hcAddonId}<input type="hidden" name="addonId" value="{$hcAddonId|escape}">{/if}
    <input type="hidden" name="modop" value="custom">
    <input type="hidden" name="a" value="clientPowerOn">
    <input type="hidden" name="hetznercloud_token" value="{$hcToken|escape}">
    <button type="submit" class="btn btn-success btn-sm">Power on</button>
</form>
{else}
<form method="post" action="clientarea.php?action=productdetails" class="d-inline-block mb-2" onsubmit="return confirm('Reboot the server now?');">
    <input type="hidden" name="id" value="{$hcServiceId|escape}">
    {if $hcAddonId}<input type="hidden" name="addonId" value="{$hcAddonId|escape}">{/if}
    <input type="hidden" name="modop" value="custom">
    <input type="hidden" name="a" value="clientReboot">
    <input type="hidden" name="hetznercloud_token" value="{$hcToken|escape}">
    <button type="submit" class="btn btn-primary btn-sm">Reboot</button>
</form>
<form method="post" action="clientarea.php?action=productdetails" class="d-inline-block mb-2" onsubmit="return confirm('Shut down the server?');">
    <input type="hidden" name="id" value="{$hcServiceId|escape}">
    {if $hcAddonId}<input type="hidden" name="addonId" value="{$hcAddonId|escape}">{/if}
    <input type="hidden" name="modop" value="custom">
    <input type="hidden" name="a" value="clientShutdown">
    <input type="hidden" name="hetznercloud_token" value="{$hcToken|escape}">
    <button type="submit" class="btn btn-secondary btn-sm">Shut down</button>
</form>
<form method="post" action="clientarea.php?action=productdetails" class="d-inline-block mb-2" onsubmit="return confirm('Cut the power? Unsaved data may be lost.');">
    <input type="hidden" name="id" value="{$hcServiceId|escape}">
    {if $hcAddonId}<input type="hidden" name="addonId" value="{$hcAddonId|escape}">{/if}
    <input type="hidden" name="modop" value="custom">
    <input type="hidden" name="a" value="clientPowerOff">
    <input type="hidden" name="hetznercloud_token" value="{$hcToken|escape}">
    <button type="submit" class="btn btn-danger btn-sm">Power off</button>
</form>
<form method="post" action="clientarea.php?action=productdetails" class="d-inline-block mb-2" onsubmit="return confirm('Replace the root password?');">
    <input type="hidden" name="id" value="{$hcServiceId|escape}">
    {if $hcAddonId}<input type="hidden" name="addonId" value="{$hcAddonId|escape}">{/if}
    <input type="hidden" name="modop" value="custom">
    <input type="hidden" name="a" value="clientResetPassword">
    <input type="hidden" name="hetznercloud_token" value="{$hcToken|escape}">
    <button type="submit" class="btn btn-secondary btn-sm">Reset root password</button>
</form>
{/if}
<form method="post" action="clientarea.php?action=productdetails" class="d-inline-block mb-2">
    <input type="hidden" name="id" value="{$hcServiceId|escape}">
    {if $hcAddonId}<input type="hidden" name="addonId" value="{$hcAddonId|escape}">{/if}
    <input type="hidden" name="modop" value="custom">
    <input type="hidden" name="a" value="clientConsole">
    <input type="hidden" name="hetznercloud_token" value="{$hcToken|escape}">
    <button type="submit" class="btn btn-secondary btn-sm">Console</button>
</form>
<form method="post" action="clientarea.php?action=productdetails" class="d-inline-block mb-2">
    <input type="hidden" name="id" value="{$hcServiceId|escape}">
    {if $hcAddonId}<input type="hidden" name="addonId" value="{$hcAddonId|escape}">{/if}
    <input type="hidden" name="modop" value="custom">
    <input type="hidden" name="a" value="clientRebuild">
    <input type="hidden" name="hetznercloud_token" value="{$hcToken|escape}">
    <button type="submit" class="btn btn-danger btn-sm">Reinstall</button>
</form>
{/if}
