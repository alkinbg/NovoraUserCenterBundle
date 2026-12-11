# Design system

UserCenter ships with its own small, neutral, responsive UI. It requires no CSS framework, JavaScript build tool, or CDN. All component styles use the `.uc` namespace. The standalone shell can be replaced; the host's layout does not have to adopt our colors or navigation.

## Level 1: configuration

`design.theme` is `auto`, `light`, or `dark`. `design.title` is a translated label or literal title. `columns` defines exactly which data is displayed, in order. Change names/labels without modifying PHP.

## Level 2: design tokens

Load your stylesheet after `bundles/novorausercenter/user-center.css`. Override any CSS custom properties on `.uc` (including `[data-uc-theme]` if overriding dark colors):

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

Other tokens cover text, muted text, surfaces, borders, semantic status colors and shadows. Maintain accessible color contrast when overriding. Do not copy the bundle's stylesheet into the host if simple token overrides suffice.

## Level 3: embed in an existing layout

Set `design.layout: admin/base.html.twig` (a trusted host template with a `body` block). That layout must load the bundle's stylesheet or an equivalent stylesheet. For layouts using a different content block, create a small bridge template extending your host layout and mapping your content block to a `body` block. For example:

```twig
{# templates/admin/novora_user_center_layout.html.twig #}
{% extends 'admin/base.html.twig' %}
{% block content %}{% block body %}{% endblock %}{% endblock %}
```

Then use `design.layout: admin/novora_user_center_layout.html.twig`. Load the CSS in the host's head:

```twig
<link rel="stylesheet" href="{{ asset('bundles/novorausercenter/user-center.css') }}">
```

The included layout is standalone and supplies a main landmark and translated page titles. A host layout should preserve the title/body blocks, supply its own main landmark, correct document language and accessible skip navigation, and avoid nesting main elements. Keep custom form themes accessible. The bundle will not modify an application's navigation, login forms or other pages. See the [browser and accessibility checks](ui-accessibility.md) for tested scope and remaining manual checks.

## Level 4: replace individual pieces

Symfony's standard template override path is `templates/bundles/NovoraUserCenterBundle/`. The public templates are `layout.html.twig`, `directory/index.html.twig`, `directory/show.html.twig`, and `directory/cell.html.twig`. The index exposes `directory_header`, `directory_filters`, `directory_table`, and `directory_pagination` Twig blocks; the profile exposes `profile_details`. Use the usual `@!NovoraUserCenter/...` syntax when extending the original template from an override to avoid recursive inheritance.

A column can set `template: admin/user-name.html.twig`. It receives `column` (metadata) and `value` (projected display value), not the user entity. The directory additionally passes `compact: true`; default list cells with more than four entries use a native disclosure in the directory, while profile values remain fully expanded. Custom cell templates can ignore this optional flag. See `examples/name-cell.html.twig` for an initials-based presentation. That is a rendering example, not avatar upload functionality. Avoid `|raw` or untrusted HTML. The default styles are only a convenience: developers can provide their own Twig/CSS entirely.

## Security Center

The optional dashboard uses the same theme and host layout. Its summary, alerts and activity blocks can be overridden independently. The uc-sc-* classes are scoped to the dashboard, with additional severity tokens on .uc-security-center (high/medium/low background and text). Preserve text labels and visible focus; color alone must not encode severity. See [Security Center](wiki/Security-Center.md).

## Preview

`examples/preview.html` is a self-contained HTML design preview, with synthetic records, functional client-side sorting/filtering, theme switching and profile navigation. The real bundle uses server-side queries; the preview illustrates the UI, not the backend or security behavior.
