export type Data = Record<string, any>;
export class ApiError extends Error {
  constructor(message: string, public status: number, public errors: Record<string,string[]> = {}) { super(message); }
}
let csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || '';
export async function api<T = Data>(path: string, options: RequestInit = {}): Promise<T> {
  const headers: Record<string,string> = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf, ...(options.headers as Record<string,string>) };
  if (options.body && !(options.body instanceof FormData)) headers['Content-Type'] = 'application/json';
  let response: Response;
  try { response = await fetch('/api/v1/'+path, { ...options, headers, credentials:'same-origin' }); }
  catch(e) { if ((e as Error).name === 'AbortError') throw e; throw new ApiError('تعذر الاتصال. تحقق من اتصالك وحاول مجددًا.',0); }
  const data = await response.json().catch(()=>({}));
  if (!response.ok) {
    if (response.status === 401) window.dispatchEvent(new Event('session-expired'));
    throw new ApiError(response.status === 419 ? 'انتهت صلاحية الصفحة. أعد تحميلها ثم حاول مجددًا.' : response.status >= 500 ? 'تعذر إكمال الطلب الآن. حاول مرة أخرى.' : data.message || 'تعذر إكمال الطلب.',response.status,data.errors);
  }
  if (data.csrf_token) csrf=data.csrf_token;
  return data as T;
}
export const send=(path:string,method:string,data?:unknown)=>api(path,{method,body:data instanceof FormData ? data : JSON.stringify(data)});
export const money=(value:unknown)=>new Intl.NumberFormat('ar-SA',{maximumFractionDigits:2,minimumFractionDigits:0}).format(Number(value || 0));
export function date(value:unknown, time=false):string {
  if(!value) return '—'; const raw=String(value); const d=new Date(raw.length===10 ? raw+'T12:00:00' : raw.replace(' ','T')+(raw.endsWith('Z')||raw.includes('+') ? '' : 'Z'));
  return Number.isNaN(d.getTime()) ? raw : new Intl.DateTimeFormat('ar-SA',{calendar:'gregory',day:'numeric',month:'short',year:'numeric',...(time ? {hour:'numeric',minute:'2-digit'} as const : {})}).format(d);
}
export function localDate(value:unknown):string {
  if(!value) return ''; const d=new Date(String(value).replace(' ','T')+'Z');
  if(Number.isNaN(d.getTime())) return '';
  return new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Riyadh',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hour12:false}).format(d).replace(' ','T');
}
