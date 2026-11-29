{**
 * plugins/generic/ojsbrWebhook/templates/settings.tpl
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Webhook endpoints of the journal: URL, secret, state, events, test and removal, and
 * the latest deliveries. Adding, removing and testing endpoints is done by js/settings.js.
 *}
<script>
	$(function() {ldelim}
		$('#ojsbrWebhookSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>
<script src="{$settingsScriptUrl|escape}"></script>
<style>
	#ojsbrWebhookSettingsForm .ojsbrWebhookEndpoint {ldelim} border: 1px solid #ddd; border-radius: 4px; padding: 1rem; margin: 0 0 1rem; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookEndpointFields {ldelim} display: flex; flex-wrap: wrap; gap: 1rem; align-items: flex-end; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookEndpointFields label {ldelim} display: block; flex: 1 1 16rem; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookEndpointFields label.ojsbrWebhookActive {ldelim} flex: 0 0 auto; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookEndpointFields input.textField {ldelim} width: 100%; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookEvents {ldelim} display: flex; flex-wrap: wrap; gap: 0.5rem 2rem; margin: 1rem 0; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookEvents fieldset {ldelim} border: 0; padding: 0; margin: 0; min-width: 12rem; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookEvents legend {ldelim} font-weight: bold; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookEvents label, #ojsbrWebhookSettingsForm .ojsbrWebhookAll {ldelim} display: block; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookEvents.ojsbrWebhookAllChecked fieldset {ldelim} opacity: 0.5; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookActions {ldelim} display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookTestOk, #ojsbrWebhookSettingsForm .ojsbrWebhookOk {ldelim} color: #00754a; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookTestError, #ojsbrWebhookSettingsForm .ojsbrWebhookError {ldelim} color: #d00a0a; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookPayload {ldelim} white-space: pre-wrap; word-break: break-word; background: #f7f7f7; border: 1px solid #ddd; padding: 1rem; {rdelim}
	#ojsbrWebhookSettingsForm .ojsbrWebhookDeliveries {ldelim} width: 100%; {rdelim}
</style>

<form
	class="pkp_form"
	id="ojsbrWebhookSettingsForm"
	method="post"
	action="{url router=PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}"
	data-test-url="{url router=PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="test"}"
	data-testing="{"plugins.generic.ojsbrWebhook.settings.testing"|translate|escape}"
	data-test-failed="{"plugins.generic.ojsbrWebhook.settings.testFailed"|translate|escape}"
>
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="ojsbrWebhookSettingsFormNotification"}
	{include file="common/formErrors.tpl"}

	{fbvFormArea id="ojsbrWebhookSettings"}
		<p>{translate key="plugins.generic.ojsbrWebhook.settings.endpoints.description"}</p>
		<ul>
			<li>{translate key="plugins.generic.ojsbrWebhook.settings.webhookUrl.description"}</li>
			<li>{translate key="plugins.generic.ojsbrWebhook.settings.webhookSecret.description"}</li>
		</ul>

		<div id="ojsbrWebhookEndpoints">
			{foreach from=$endpointRows item=endpoint key=row}
				<div class="ojsbrWebhookEndpoint">
					<div class="ojsbrWebhookEndpointFields">
						<label>
							{translate key="plugins.generic.ojsbrWebhook.settings.webhookUrl"}
							<input type="text" name="endpointUrl[{$row|escape}]" value="{$endpoint.url|escape}" class="textField" placeholder="https://">
						</label>
						<label>
							{translate key="plugins.generic.ojsbrWebhook.settings.webhookSecret"}
							<input type="text" name="endpointSecret[{$row|escape}]" value="{$endpoint.secret|escape}" class="textField" autocomplete="off">
						</label>
						<label class="ojsbrWebhookActive">
							<input type="checkbox" name="endpointActive[{$row|escape}]" value="1"{if $endpoint.active} checked{/if}>
							{translate key="plugins.generic.ojsbrWebhook.settings.active"}
						</label>
					</div>

					<h4>{translate key="plugins.generic.ojsbrWebhook.settings.events"}</h4>
					<label class="ojsbrWebhookAll">
						<input type="checkbox" class="ojsbrWebhookAllEvents" name="endpointEvents[{$row|escape}][]" value="{$eventAll|escape}"{if in_array($eventAll, $endpoint.events)} checked{/if}>
						<strong>{translate key="plugins.generic.ojsbrWebhook.event.all"}</strong>
					</label>
					<div class="ojsbrWebhookEvents{if in_array($eventAll, $endpoint.events)} ojsbrWebhookAllChecked{/if}">
						{foreach from=$eventGroups item=group}
							<fieldset>
								<legend>{$group.label|escape}</legend>
								{foreach from=$group.events item=label key=event}
									<label>
										<input type="checkbox" name="endpointEvents[{$row|escape}][]" value="{$event|escape}"{if in_array($event, $endpoint.events)} checked{/if}>
										{$label|escape} <code>{$event|escape}</code>
									</label>
								{/foreach}
							</fieldset>
						{/foreach}
					</div>

					<div class="ojsbrWebhookActions">
						<label>
							{translate key="plugins.generic.ojsbrWebhook.settings.testEvent"}
							<select class="ojsbrWebhookTestEventSelect">
								{foreach from=$eventLabels item=label key=event}
									<option value="{$event|escape}">{$label|escape}</option>
								{/foreach}
							</select>
						</label>
						<button type="button" class="pkpButton ojsbrWebhookTestEndpoint">{translate key="plugins.generic.ojsbrWebhook.settings.testEndpoint"}</button>
						<button type="button" class="pkpButton ojsbrWebhookRemoveEndpoint">{translate key="common.delete"}</button>
						<span class="ojsbrWebhookTestResult" role="status"></span>
					</div>
				</div>
			{/foreach}
		</div>

		<p>
			<button type="button" class="pkpButton" id="ojsbrWebhookAddEndpoint">{translate key="plugins.generic.ojsbrWebhook.settings.addEndpoint"}</button>
		</p>

		<h3>{translate key="plugins.generic.ojsbrWebhook.settings.deliveries"}</h3>
		<p>{translate key="plugins.generic.ojsbrWebhook.settings.deliveries.description"}</p>
		{if $deliveries}
			<table class="pkpTable ojsbrWebhookDeliveries">
				<thead>
					<tr>
						<th>{translate key="plugins.generic.ojsbrWebhook.settings.deliveries.date"}</th>
						<th>{translate key="plugins.generic.ojsbrWebhook.settings.deliveries.event"}</th>
						<th>{translate key="plugins.generic.ojsbrWebhook.settings.deliveries.endpoint"}</th>
						<th>{translate key="plugins.generic.ojsbrWebhook.settings.deliveries.result"}</th>
						<th>{translate key="plugins.generic.ojsbrWebhook.settings.deliveries.attempt"}</th>
					</tr>
				</thead>
				<tbody>
					{foreach from=$deliveries item=delivery}
						<tr>
							<td>{$delivery.date|escape}</td>
							<td>
								{if isset($eventLabels[$delivery.event])}{$eventLabels[$delivery.event]|escape}{else}{$delivery.event|escape}{/if}
								{if $delivery.test}({translate key="plugins.generic.ojsbrWebhook.settings.deliveries.test"}){/if}
							</td>
							<td>{$delivery.host|escape}</td>
							<td class="{if $delivery.ok}ojsbrWebhookOk{else}ojsbrWebhookError{/if}">HTTP {$delivery.statusCode|escape} {$delivery.error|escape}</td>
							<td>{$delivery.attempt|escape}</td>
						</tr>
					{/foreach}
				</tbody>
			</table>
		{else}
			<p><em>{translate key="plugins.generic.ojsbrWebhook.settings.deliveries.empty"}</em></p>
		{/if}

		<h3>{translate key="plugins.generic.ojsbrWebhook.settings.payloadExample"}</h3>
		<pre class="ojsbrWebhookPayload">{
  "id": "6f1c2a7e-8b1d-4c55-9f0e-2d7a1b3c4e5f",
  "event": "submission.submitted",
  "payloadVersion": 2,
  "occurredAt": "2026-11-29T19:20:00+00:00",
  "test": false,
  "contextId": 1,
  "baseUrl": "https://journal.example.org",
  "context": { "id": 1, "path": "journal", "name": "Journal", "acronym": "JRN", "url": "https://journal.example.org/index.php/journal" },
  "actor": { "id": 7, "username": "author", "fullName": "Ana Silva", "email": "ana@example.org", "orcid": null },
  "submission": {
    "id": 123, "status": 1, "statusName": "queued", "stageId": 1, "stageName": "submission",
    "submissionProgress": "", "isSubmitted": true, "dateSubmitted": "2026-11-29 16:20:00",
    "title": "Article title", "authors": [ { "fullName": "Ana Silva", "email": "ana@example.org", "isPrimaryContact": true } ],
    "urls": { "workflow": "https://journal.example.org/index.php/journal/workflow/access/123" }
  },
  "object": { "id": 123, "class": "APP\\submission\\Submission", "submissionId": null, "contextId": 1, "data": { } }
}</pre>
	{/fbvFormArea}

	{fbvFormButtons submitText="common.save" hideCancel=true}
</form>
