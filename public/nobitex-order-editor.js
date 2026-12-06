(() => {
 const section=document.createElement('section');section.id='publicStrategyApiPanel';
 section.innerHTML=`<details><summary><b>API عمومی بارگذاری استراتژی</b></summary><p>همان JSON کامل استراتژی را بدون ورود یا توکن به آدرس زیر POST کنید. ارسال‌ها برای سیدمجتبی اشکوفراز ثبت می‌شوند.</p><pre data-url dir="ltr" style="white-space:pre-wrap;overflow-wrap:anywhere;user-select:all"></pre><p><a href="guides/strategy-scheduler-openapi.json" target="_blank" rel="noopener">فایل OpenAPI</a> · <a href="guides/strategy-scheduler.md" target="_blank" rel="noopener">راهنمای اتصال</a></p><p>آپلود فقط استراتژی را برای پایش ثبت می‌کند. معامله تنها پس از هشدار واجد شرایط و روشن بودن معاملات نوبیتکس اجرا می‌شود.</p></details>`;
 section.querySelector('[data-url]').textContent=new URL('strategy-upload.php',location.href).href;
 const main=document.querySelector('main')||document.body;const place=()=>{const footer=main.querySelector('footer');if(window.appSettings)main.insertBefore(window.appSettings,footer);main.insertBefore(section,footer);};place();window.addEventListener('DOMContentLoaded',place,{once:true});
})();
