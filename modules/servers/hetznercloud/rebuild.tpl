<h3>Reinstall the operating system</h3>
<div class="alert alert-danger">Reinstalling erases all data on the server&#039;s disk. This cannot be undone.</div>
<form method="post" action="clientarea.php?action=productdetails" class="d-inline-block mb-2">
    <input type="hidden" name="id" value="{$hcServiceId|escape}">
    {if $hcAddonId}<input type="hidden" name="addonId" value="{$hcAddonId|escape}">{/if}
    <input type="hidden" name="modop" value="custom">
    <input type="hidden" name="a" value="clientRebuild">
    <input type="hidden" name="hetznercloud_token" value="{$hcToken|escape}">
    <div class="form-group mb-3">
        <label for="hc-image">Operating system</label>
        <select id="hc-image" name="image" class="form-control" required>
            <option value="">Choose&hellip;</option>
{foreach $images as $name => $description}
            <option value="{$name|escape}">{$description|escape}</option>
{/foreach}
        </select>
    </div>
    <div class="form-group mb-3">
        <label><input type="checkbox" name="confirm" value="1" required> Erase all data and reinstall</label>
    </div>
    <button type="submit" class="btn btn-danger">Reinstall</button>
</form>
<p><a href="clientarea.php?action=productdetails&amp;id={$hcServiceId|escape}">Back to server</a></p>
