# Internationalization

English is the reference language for Novora UserCenter, documentation, public releases, source code and demonstrations. The bundle ships complete English and Bulgarian XLIFF catalogues in the NovoraUserCenter translation domain. It follows the host's request locale rather than changing the language of the entire application.

## Host configuration

Retain the application's own default locale and existing translator settings. Include English as a fallback so unsupported locales render English bundle messages instead of message IDs. For example, a German application can use:

```yaml
framework:
    default_locale: de
    translator:
        fallbacks: ['en']
```

If other fallbacks are already configured, retain them in their existing order and append en if absent. This is a host configuration example, not a required change of the application's primary language. The bundle does not replace the global translator or silently alter the host's fallback chain. Without a suitable fallback, an unsupported locale can expose untranslated message IDs.

Symfony resolves regional locales such as en_GB and bg_BG through its normal catalogue/parent-locale mechanism. Actual availability also depends on the host's locale and translation configuration. Configured field labels, host form labels and custom detector names are the responsibility of the host; user data is never translated.

## Override or add a language

Create translations/NovoraUserCenter.de.yaml (or XLIFF) in your application, using the existing message keys. For example:

```yaml
directory.title: Benutzerverwaltung
directory.search: Suchen
directory.view_account: 'Konto %id% anzeigen'
```

Use the NovoraUserCenter domain for custom column labels and custom risk detector translations. Do not edit the installed vendor files. Preserve placeholder names such as %id%, %count%, %time% and %limit%. Symfony's validator and security messages use their own domains; configure those independently in the host. A translated directory does not automatically translate host-owned navigation or custom forms.

## Recovery email language

The configured recovery.locale selects the language for the asynchronous email subject and both body formats. Its default is en, independent of the worker/request locale. Configure a supported locale, or provide a host catalogue and appropriate fallback. A host layout or mail template override must use the correct language metadata for its actual content. Do not infer a recipient's language from an email address.

## Quality and contributions

Run python3 tests/internationalization.py to check all shipped catalogues for identical key sets, nonempty translations, matching placeholders and literal bundle translation references. The PHPUnit suite checks real Symfony locale resolution for en, bg, en_GB, bg_BG, de and ja with an English fallback, host overrides, and both recovery email templates. The installed-kernel check verifies the shipped catalogues load through the normal framework integration. Public English views are also checked in the real browser suite. The character check is a regression guard, not a language classifier or a linguistic review.

For new languages, submit translations against the English catalogue, preserve existing message IDs and parameters, and include appropriate browser/layout checks. Keep code comments, logs, exception text, configuration examples, documentation, issues, PRs and release notes in English. Localized resources and synthetic Unicode search test data are welcome. Public presentation screenshots use English; localized screenshots remain available in the separate browser regression artifacts.

See the [English showcase](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/screenshots.md) and [design guide](Design-and-Theming.md).

[Back to home](Home.md)
