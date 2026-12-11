# Design and theming

The default interface is standalone, responsive and scoped to the `.uc` CSS namespace. No JavaScript build tool, CSS framework or CDN is required.

## Theme tokens

Load the bundle stylesheet, then your own:

```css
.uc {
    --uc-primary: #087c71;
    --uc-primary-hover: #06665d;
    --uc-focus: #087c71;
    --uc-radius: 6px;
    --uc-control-radius: 4px;
    --uc-font: system-ui, sans-serif;
    --uc-space: 16px;
    --uc-max-width: 100%;
}
```

Select `design.theme: light`, `dark` or `auto`. Preserve contrast and visible keyboard focus when changing tokens, including the control border and invalid-field tokens. Keep the wide directory table keyboard-scrollable; long default list values use an expandable disclosure in the directory and remain fully visible in profiles. Host layouts must preserve document titles, language, a main landmark and accessible navigation.

## Host layout

Set `design.layout: admin/base.html.twig` and supply a `body` block or a small bridge template. Include the stylesheet with Symfony's asset helper. The host remains responsible for navigation and other page chrome.

Override templates in `templates/bundles/NovoraUserCenterBundle/` or use custom cell templates. The directory exposes header, filters, table and pagination blocks; the profile exposes a details block. The [Security Center](Security-Center.md) exposes summary, alerts and activity blocks and namespaced uc-sc-* styles.

Read the full [design guide](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/docs/design.md), [stylesheet](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/public/user-center.css) and [preview source](https://github.com/alkinbg/NovoraUserCenterBundle/blob/main/examples/preview.html). The preview uses synthetic data and is not a running Symfony application.

[Back to home](Home.md)
