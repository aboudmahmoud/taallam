# ملف Figma

الملف: https://www.figma.com/design/UVp6FSxsWOTTrJMcnQNPlw

إضافة محلية (plugin) تبني الملف كله: متغيرات الألوان، أنماط الخطوط، المكوّنات، و188 شاشة كطبقات قابلة للتعديل. إعادة تشغيلها تستبدل ما بنته سابقًا، فانسخ أي شاشة عدّلتها بيدك قبل إعادة التشغيل.

1. شغّل الخادم والويب بوضع التجربة.
2. سجّل الشاشات: `node design/figma/capture.mjs <مجلد> "مدرسة النور" "" "/,/levels" "01-إدارة"` (وللهاتف أضف `375 812`)، وسطح المكتب من `design/figma/desktop`، وصور تطبيق أندرويد JPG في `<مجلد>/phone`.
3. `node design/figma/build.mjs <مجلد>` يكتب `ui.html` (لا يُرفع إلى المستودع).
4. في Figma Desktop: Plugins ← Development ← Import plugin from manifest ← `design/figma/manifest.json` ثم شغّل Taallam UI.
