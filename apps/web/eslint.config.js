import pluginVue from 'eslint-plugin-vue'
import tseslint from 'typescript-eslint'

export default tseslint.config(
  { ignores: ['dist/', 'node_modules/', 'playwright-report/', 'test-results/'] },
  ...tseslint.configs.recommended,
  ...pluginVue.configs['flat/recommended'],
  {
    files: ['**/*.vue'],
    languageOptions: { parserOptions: { parser: tseslint.parser } },
  },
  {
    // Sin Prettier: se desactivan las reglas puramente de formato de eslint-plugin-vue.
    rules: {
      'vue/max-attributes-per-line': 'off',
      'vue/singleline-html-element-content-newline': 'off',
      'vue/multiline-html-element-content-newline': 'off',
      'vue/html-self-closing': 'off',
      'vue/html-indent': 'off',
      'vue/html-closing-bracket-newline': 'off',
    },
  },
  {
    // Los componentes de shadcn-vue se llaman como en la librería (Button, Card…).
    files: ['src/components/ui/**/*.vue'],
    rules: { 'vue/multi-word-component-names': 'off', 'vue/require-default-prop': 'off' },
  },
  {
    // `fetch` directo prohibido: todo pasa por apiFetch (cookie + CSRF).
    files: ['src/**/*.{ts,vue}'],
    ignores: ['src/api/client.ts'],
    rules: {
      'no-restricted-globals': [
        'error',
        { name: 'fetch', message: 'Usa apiFetch de @/api.' },
        { name: 'indexedDB', message: 'No se persisten datos de personas en el navegador.' },
      ],
    },
  },
  {
    // Defensa en profundidad, no garantía: prohíbe el uso directo de localStorage, sessionStorage e indexedDB
    // (también vía window/globalThis); no detecta alias ni acceso dinámico.
    files: ['src/**/*.{ts,vue}'],
    rules: {
      'no-restricted-properties': [
        'error',
        ...['localStorage', 'sessionStorage'].flatMap((name) => [
          { object: name, message: 'No se persisten datos de personas en el navegador.' },
          { object: 'window', property: name, message: 'No se persisten datos de personas en el navegador.' },
          { object: 'globalThis', property: name, message: 'No se persisten datos de personas en el navegador.' },
        ]),
        { object: 'window', property: 'indexedDB', message: 'No se persisten datos de personas en el navegador.' },
        { object: 'globalThis', property: 'indexedDB', message: 'No se persisten datos de personas en el navegador.' },
      ],
    },
  },
)
