/* Block editor UI for wpos/receptionist (no build step). The front end is
   rendered on the server (Embed::markup); here we show a placeholder and the
   two settings. */
(function (wp) {
  if (!wp || !wp.blocks) return;
  var el = wp.element.createElement;
  var __ = wp.i18n.__;
  var InspectorControls = wp.blockEditor.InspectorControls;
  var useBlockProps = wp.blockEditor.useBlockProps;
  var C = wp.components;

  wp.blocks.registerBlockType('wpos/receptionist', {
    edit: function (props) {
      var a = props.attributes;
      var set = props.setAttributes;
      var blockProps = useBlockProps({
        style: {
          border: '1px dashed #b6bcc6', borderRadius: 12, background: '#f8f9fb', color: '#5b616b', textAlign: 'center',
          padding: a.mode === 'button' ? '12px 16px' : '0 16px', minHeight: a.mode === 'button' ? 0 : Math.min(a.height || 520, 360),
          display: 'flex', alignItems: 'center', justifyContent: 'center', flexDirection: 'column', gap: 6
        }
      });
      return el(wp.element.Fragment, null,
        el(InspectorControls, null,
          el(C.PanelBody, { title: __('Site Agents', 'ai-agent-for-wpos') },
            el(C.SelectControl, {
              label: __('Show as', 'ai-agent-for-wpos'), value: a.mode,
              options: [
                { label: __('Chat in the page', 'ai-agent-for-wpos'), value: 'inline' },
                { label: __('Button that opens the chat', 'ai-agent-for-wpos'), value: 'button' }
              ],
              onChange: function (v) { set({ mode: v }); }
            }),
            a.mode === 'inline'
              ? el(C.RangeControl, { label: __('Height', 'ai-agent-for-wpos'), value: a.height, min: 360, max: 900, step: 10, onChange: function (v) { set({ height: v }); } })
              : el(C.TextControl, { label: __('Button text', 'ai-agent-for-wpos'), value: a.label, placeholder: __('Chat with us', 'ai-agent-for-wpos'), onChange: function (v) { set({ label: v }); } }),
            (window.WPOS_EXPERIENCE_LIST || []).length ? el(C.SelectControl, {
              label: __('Experience', 'ai-agent-for-wpos'), value: a.experience,
              help: __('A quiz, AI search bar, concierge… built in WPOS. Leave empty for the plain chat.', 'ai-agent-for-wpos'),
              options: [{ label: __('Plain chat', 'ai-agent-for-wpos'), value: '' }].concat(window.WPOS_EXPERIENCE_LIST.map(function (x) { return { label: x.name, value: x.id }; })),
              onChange: function (v) { set({ experience: v }); }
            }) : null,
            (window.WPOS_AGENT_LIST || []).length > 1 ? el(C.SelectControl, {
              label: __('Assistant', 'ai-agent-for-wpos'), value: a.agent,
              options: [{ label: __('The one this page shows', 'ai-agent-for-wpos'), value: '' }].concat(window.WPOS_AGENT_LIST.map(function (x) { return { label: x.name, value: x.id }; })),
              onChange: function (v) { set({ agent: v }); }
            }) : null,
            el('p', { style: { fontSize: 12, color: '#757575' } }, __('Name, colours and behaviour are set in WPOS AI → Site Agents, or just ask WPOS.', 'ai-agent-for-wpos'))
          )
        ),
        el('div', blockProps,
          el('strong', null, a.mode === 'button' ? (a.label || __('Chat with us', 'ai-agent-for-wpos')) : __('Site Agents', 'ai-agent-for-wpos')),
          el('span', { style: { fontSize: 12 } }, a.mode === 'button' ? __('Opens your site agent', 'ai-agent-for-wpos') : __('Your site agent appears here on the live page', 'ai-agent-for-wpos'))
        )
      );
    },
    save: function () { return null; }
  });
})(window.wp);
