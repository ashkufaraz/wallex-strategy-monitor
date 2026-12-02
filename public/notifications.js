const panelNotifications = {
  cursor: null,
  processing: false,
  process(alerts, send) {
    if(this.processing)return;
    const key='wallex-notification-cursor-v1';
    if(this.cursor===null){
      let saved=null;try{saved=window.localStorage?.getItem(key);}catch(e){}
      this.cursor=saved!==null&&Number.isSafeInteger(Number(saved))&&Number(saved)>=0?Number(saved):Math.max(0,...alerts.map(a=>a.id));
      try{window.localStorage?.setItem(key,String(this.cursor));}catch(e){}
    }
    for(const a of [...alerts].sort((a,b)=>a.id-b.id)){
      if(a.id<=this.cursor)continue;
      const sent=send(a);
      if(sent&&typeof sent.then==='function'){
        this.processing=true;
        return sent.then(ok=>{if(ok){this.cursor=a.id;try{window.localStorage?.setItem(key,String(this.cursor));}catch(e){}}this.processing=false;if(ok)return this.process(alerts,send);},()=>{this.processing=false;});
      }
      if(!sent)break; // Do not lose an alert when permission or construction fails.
      this.cursor=a.id;
      try{window.localStorage?.setItem(key,String(this.cursor));}catch(e){}
    }
  },
  problem() {
    if (!window.isSecureContext) return 'اعلان به محیط امن نیاز دارد. برنامه را از http://127.0.0.1:8080 یا localhost باز کنید؛ برای آدرس شبکه HTTPS لازم است.';
    if (!('Notification' in window)) return 'این مرورگر اعلان سیستم را پشتیبانی نمی‌کند. برنامه را در Chrome یا Edge باز کنید.';
    if (Notification.permission === 'denied') return 'اعلان این سایت مسدود است. از تنظیمات سایت کنار نوار آدرس، Notifications را روی Allow بگذارید و صفحه را تازه کنید.';
    return null;
  },
  status() {
    return this.problem() || (Notification.permission === 'granted'
      ? 'اجازهٔ اعلان مرورگر فعال است. نمایش اعلان به تنظیمات اعلان ویندوز نیز بستگی دارد.'
      : 'اجازهٔ اعلان هنوز داده نشده است؛ «فعال‌سازی اعلان مرورگر» را بزنید.');
  },
  async enable(report) {
    const problem = this.problem();
    if (problem) { report(problem, true); return; }
    try {
      const result = await Notification.requestPermission();
      report(this.status(), result !== 'granted');
    } catch (error) { report('درخواست اجازهٔ اعلان ناموفق بود: ' + error.message, true); }
  },
  send(title, body, tag, report, received=()=>{}) {
    const problem = this.problem();
    if (problem) { report(problem, true); return false; }
    if (Notification.permission !== 'granted') {
      report('ابتدا «فعال‌سازی اعلان مرورگر» را بزنید و اجازه را تأیید کنید.', true);
      return false;
    }
    if(typeof navigator!=='undefined'&&navigator.serviceWorker)return this.serviceSend(title,body,tag,report,received);
    try {
      const notification = new Notification(title, { body, tag, lang: 'fa', dir: 'rtl', requireInteraction: true });
      return new Promise(resolve=>{
      let settled=false;
      const finish=ok=>{if(settled)return;settled=true;clearTimeout(timer);resolve(ok);};
      const timer=setTimeout(()=>{report('\u0646\u0645\u0627\u06cc\u0634 \u0627\u0639\u0644\u0627\u0646 \u062a\u0623\u06cc\u06cc\u062f \u0646\u0634\u062f.',true);finish(false);},15000);
      notification.onclick = () => { window.focus(); notification.close(); };
      notification.onshow = () => {if(settled)return;finish(true);received();report('اعلان هشدار توسط مرورگر نمایش داده شد.', false);};
      notification.onerror = () => {if(settled)return;finish(false);report('مرورگر نتوانست اعلان را نمایش دهد. تنظیمات اعلان مرورگر و ویندوز را بررسی کنید.', true);
      };
      });
    } catch (error) {
      if(typeof navigator!=='undefined'&&navigator.serviceWorker)return this.serviceSend(title,body,tag,report,received);
      report('ساخت اعلان ناموفق بود: ' + error.message, true);
      return false;
    }
  },
  async serviceSend(title,body,tag,report,received=()=>{}){
    try{
      await navigator.serviceWorker.register('notification-sw.js');
      let timer;
      const registration=await Promise.race([navigator.serviceWorker.ready,new Promise((_,reject)=>{timer=setTimeout(()=>reject(Error('Notification service worker activation timed out')),15000);})]).finally(()=>clearTimeout(timer));
      await registration.showNotification(title,{body,tag,lang:'fa',dir:'rtl',requireInteraction:true,data:{url:registration.scope}});
      received();
      report('اعلان به سیستم اعلان دستگاه تحویل داده شد.',false);return true;
    }catch(error){report('ارسال اعلان دستگاه ناموفق بود: '+error.message,true);return false;}
  }
};
