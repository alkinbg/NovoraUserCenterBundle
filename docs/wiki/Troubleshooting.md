# Troubleshooting

| Symptom | Check |
| --- | --- |
| Unknown configuration key | Verify bundle registration and use novora_user_center |
| Missing routes | Import config/routes.php and run debug:router |
| 401 or login redirect | Ensure the user has a fully authenticated session in the host firewall |
| 403 | Check the dedicated role and whether impersonation is active |
| Missing stylesheet | Run assets:install public and check that the host layout loads the bundle CSS |
| Unknown mapped field | Use the Doctrine property name, not the database column |
| Unsupported identifier or association | Use a custom directory adapter |
| Unexpected tenant-wide access | Remove access until a correctly scoped adapter is installed |

Inspect configuration and route registration with:

```bash
php bin/console lint:container
php bin/console debug:config novora_user_center
php bin/console debug:router novora_user_center_index
```

If a bug remains, file a minimal reproducible example with synthetic data. Report security issues privately.

[Back to home](Home.md)
