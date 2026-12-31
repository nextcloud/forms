<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Templates

If you build similar forms regularly, open the menu of one of them and choose "Save as template". Forms stores the template in your Templates folder and offers it the next time you create a form.

If a colleague sends you a [form file](DataStructure.md#form-file), put it into your Templates folder to use it as a template too.

## Templates for your organization

Administrators can choose which templates new users start with. The setting is in the configuration of Nextcloud, not in Forms.

1. Export the form from its menu in Forms. You get a file such as `Event registration.form.json`. If you rename it, keep the `.form.json` at the end.
2. Copy the file to a folder on the server that the web server can read, for example `/path/to/templates`.
3. Set that folder in `config/config.php`:

    ```php
    'templatedirectory' => '/path/to/templates',
    ```

Log in with a new account to check the result. The template should show up when you create a form.

Other apps get their templates from the same folder. Once you set it, new users no longer get the example templates that come with Nextcloud, so copy the ones you want to keep into your folder.

The Nextcloud administration manual describes the [`templatedirectory`](https://docs.nextcloud.com/server/stable/admin_manual/configuration_server/config_sample_php_parameters.html#templatedirectory) setting in detail. It also explains [how to change the name of the Templates folder](https://docs.nextcloud.com/server/stable/admin_manual/configuration_files/default_files_configuration.html#default-file-templates) for new users.

### Separate templates for each language

Put `{lang}` into the path:

```php
'templatedirectory' => '/path/to/templates/{lang}',
```

Then create a folder for each language, named after its Nextcloud language code, such as `de` or `fr`. Also create a folder named `default` for users whose language has no folder. Without it, they get no templates.

For a regional language such as `de_DE`, Nextcloud looks for `de_DE` first, then `de`, then `default`. It uses only the first folder it finds, so put templates meant for everyone into each folder.

### Existing users

Nextcloud copies the templates to a user's files once, normally at the first login. Users who have logged in before do not get them, and nobody who already has the templates gets your later changes. You can share the files with these users and ask them to copy the files into their Templates folder.

### If new users do not get the templates

Nextcloud copies the templates only if the Templates folder of the user is still empty. Check [`skeletondirectory`](https://docs.nextcloud.com/server/stable/admin_manual/configuration_server/config_sample_php_parameters.html#skeletondirectory) in `config/config.php`, which sets the folder with the files every new user starts with.

With `skeletondirectory` set to `''`, Nextcloud copies nothing at the first login. Users can then open the Files app and choose "New" and "Create templates folder", which also copies your templates.

If the skeleton folder has a Templates folder of its own with files in it, Nextcloud leaves out your templates. Move those files to the folder you set as `templatedirectory`.

The templates are also missing if a user had no Templates folder and used "Save as template". Forms then creates the folder with only that template in it.
