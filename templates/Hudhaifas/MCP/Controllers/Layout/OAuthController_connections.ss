<% include Hudhaifas/MCP/Controllers/OAuthStyle %>
<div class="mcp-oauth">
    <h1>$Title</h1>
    <% if $Connections %>
        <ul>
            <% loop $Connections %>
                <li>
                    <div>
                        <strong>$Connection.Title</strong>
                        <small>$Level · <%t Hudhaifas\MCP\Controllers\OAuthController.SINCE "Connected {date}" date=$Connection.Created.Date %></small>
                        <% if $Connection.LastUsed %><small><%t Hudhaifas\MCP\Controllers\OAuthController.LAST_USED "Last used {date}" date=$Connection.LastUsed.Date %></small><% end_if %>
                    </div>
                    <form method="post" action="$Top.ConnectionsLink">
                        <input type="hidden" name="ID" value="$Connection.ID">
                        <input type="hidden" name="SecurityID" value="$Top.SecurityID.ATT">
                        <button type="submit" class="btn btn-secondary"><%t Hudhaifas\MCP\Controllers\OAuthController.DISCONNECT "Disconnect" %></button>
                    </form>
                    <% loop $Options %>
                        <form method="post" action="$Top.ConnectionsLink">
                            <input type="hidden" name="ID" value="$Up.Connection.ID">
                            <input type="hidden" name="SecurityID" value="$Top.SecurityID.ATT">
                            <input type="hidden" name="option" value="$Name">
                            <span>$Label</span>
                            <button type="submit" name="value" value="<% if $On %>0<% else %>1<% end_if %>" class="btn btn-secondary"><% if $On %><%t Hudhaifas\MCP\Controllers\OAuthController.TURN_OFF "Turn off" %><% else %><%t Hudhaifas\MCP\Controllers\OAuthController.TURN_ON "Turn on" %><% end_if %></button>
                        </form>
                    <% end_loop %>
                </li>
            <% end_loop %>
        </ul>
    <% else %>
        <p><%t Hudhaifas\MCP\Controllers\OAuthController.NONE "No assistant is connected to your account." %></p>
    <% end_if %>
</div>
