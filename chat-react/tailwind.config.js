/** @type {import('tailwindcss').Config} */
export default {
  content: ['./src/**/*.{ts,tsx}'],
  theme: {
    extend: {
      fontFamily: {
        sans: ['Reddit Sans', 'Inter', 'system-ui', 'sans-serif'],
      },

      colors: {
        // Dark background ramp (B0 = darkest → B7 = lightest)
        'B0-DM':   '#0B0B0B',
        'B1-DM':   '#0C0C0C',
        'B1_5-DM': '#0F0F0F', // Figma: B1.5-DM
        'B2-DM':   '#111111',
        'B2_5-DM': '#141414', // Figma: B2.5-DM
        'B3-DM':   '#171717',
        'B3_5-DM': '#191919', // Figma: B3.5-DM
        'B4-DM':   '#1A1A1A',
        'B5-DM':   '#1C1C1C',
        'B6-DM':   '#222222',
        'B7-DM':   '#252525',

        // Grey text / icon ramp
        'G0-DM': '#575757',
        'G1-DM': '#797979',
        'G2-DM': '#9F9F9F',
        'G3-DM': '#D9D9D9',

        // White / light-mode foregrounds
        'W-GM':  '#FFFFFF',
        'W1-LM': '#F2F2F3',
        'W2-LM': '#F0F0F1',
        'W3-LM': '#D9D9D9',

        // Brand / accent / status / scrim — unnamed Figma fills (kept under their fill_XXX IDs)
        'fill_QH65CO': '#8A38F5',                 // brand purple / focus stroke
        'fill_EJ8PKH': '#1B2534',                 // user message bubble fill
        'fill_IBCZ5K': '#936344',                 // running task ring
        'fill_JCZDN6': 'rgba(147, 99, 68, 0.07)', // running pill backplate
        'fill_D3Q1CJ': '#36864A',                 // finished ring + "Published" text
        'fill_J9WO56': 'rgba(54, 134, 74, 0.07)', // finished pill backplate
        'fill_X6P9E9': 'rgba(0, 0, 0, 0.38)',     // preview hover/maximize scrim
        'fill_8109TP': '#86DA9A',                 // reserved — success
        'fill_0GVXIG': '#253629',                 // reserved — success surface
      },
    },
  },
  plugins: [],
};
