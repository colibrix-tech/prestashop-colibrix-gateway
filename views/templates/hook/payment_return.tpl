<div class="box">
  <p>{$presta_plugin_message|escape:'htmlall':'UTF-8'}</p>
  <ul class="list-unstyled">
    <li><strong>{$presta_plugin_method_label|escape:'htmlall':'UTF-8'}:</strong> {$presta_plugin_method_value|escape:'htmlall':'UTF-8'}</li>
    {if $presta_plugin_tracking_value}
      <li><strong>{$presta_plugin_tracking_label|escape:'htmlall':'UTF-8'}:</strong> {$presta_plugin_tracking_value|escape:'htmlall':'UTF-8'}</li>
    {/if}
    {if $presta_plugin_uid_value}
      <li><strong>{$presta_plugin_uid_label|escape:'htmlall':'UTF-8'}:</strong> {$presta_plugin_uid_value|escape:'htmlall':'UTF-8'}</li>
    {/if}
    {if $presta_plugin_status_value}
      <li><strong>{$presta_plugin_status_label|escape:'htmlall':'UTF-8'}:</strong> {$presta_plugin_status_value|escape:'htmlall':'UTF-8'}</li>
    {/if}
  </ul>
</div>
