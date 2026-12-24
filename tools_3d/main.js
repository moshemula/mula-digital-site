import * as T from 'three';
import {RoomEnvironment} from 'three/examples/jsm/environments/RoomEnvironment.js';
import {RoundedBoxGeometry} from 'three/examples/jsm/geometries/RoundedBoxGeometry.js';
import {N,LAND} from './land.js';
const {PI,sin,cos,min,max,sqrt,abs}=Math;
const cl=(x,a=0,b=1)=>min(b,max(a,x)),sm=(a,b,x)=>{x=cl((x-a)/(b-a));return x*x*(3-2*x)},mix=(a,b,k)=>a+(b-a)*k;
const back=x=>{x=cl(x);const c=1.4;return 1+(c+1)*(x-1)**3+c*(x-1)**2};
let seed=7;const R=()=>{seed=(seed*16807)%2147483647;return seed/2147483647};
const std=(c,r=.6,m=0,o={})=>new T.MeshStandardMaterial({color:c,roughness:r,metalness:m,...o});
const phy=(c,o={})=>new T.MeshPhysicalMaterial({color:c,roughness:.35,...o});
function M(g,m,x=0,y=0,z=0,sh=true){const o=new T.Mesh(g,m);o.position.set(x,y,z);o.castShadow=o.receiveShadow=sh;return o}
const box=(w,h,d,m,x,y,z,r=.02)=>M(new RoundedBoxGeometry(w,h,d,3,min(r,w/2.01,h/2.01,d/2.01)),m,x,y,z);
function tex(w,h,f){const c=document.createElement('canvas');c.width=w;c.height=h;f(c.getContext('2d'),w,h);const t=new T.CanvasTexture(c);t.colorSpace=T.SRGBColorSpace;t.anisotropy=8;return t}
function floor(g,y,op=.25,s=14){const m=M(new T.PlaneGeometry(s,s),new T.ShadowMaterial({opacity:op}),0,y,0);m.rotation.x=-PI/2;m.castShadow=false;g.add(m)}
const S={};

/* הראלה: ניירות מפוזרים שהופכים לערימות מסודרות */
S.harela=()=>{const g=new T.Group();floor(g,-1.5,.35);
 const mk=i=>tex(256,344,(c,w,h)=>{c.fillStyle='#fbfaf6';c.fillRect(0,0,w,h);c.fillStyle='#2b3f8f';c.fillRect(w-110,24,86,14);c.fillStyle='#c3c8d6';for(let k=0;k<9;k++){const l=90+((k*37+i*53)%70);c.fillRect(w-24-l,66+k*24,l,7);c.fillRect(24,66+k*24,34,7)}c.fillStyle='#4A5FD0';c.fillRect(24,h-46,80,20)});
 const edge=std('#e9e7e0',.8),blue=std('#6C82F5',.45),A=[];const tx=[0,1,2].map(i=>std('#fff',.75,0,{map:mk(i)}));
 const geo=new T.BoxGeometry(1.02,.05,1.36);const H=[9,15,22,30],X=[-1.95,-.65,.65,1.95];
 H.forEach((n,s)=>{for(let i=0;i<n;i++){const last=s===3,top=tx[i%3],m=M(geo,last?blue:[edge,edge,top,edge,edge,edge]);
  const a=R()*2*PI,r=1.1+R()*1.9;m.userData={s,i,last,c:[cos(a)*r*.86,(R()-.42)*3.9,sin(a)*r*.7],q:[R()*6,R()*6,R()*6],w:.4+R(),to:[X[s]+(R()-.5)*.05,-1.47+i*.056,(R()-.5)*.05],ry:(R()-.5)*.09,d:R()*.16};g.add(m);A.push(m)}});
 return{g,cam:[2.6,2.6,7.6],fit:[6.2,5],up(p,t){for(const m of A){const u=m.userData;let k;
   if(u.last){k=sm(.66+u.i*.006,.8+u.i*.006,p);m.visible=k>.001;m.position.set(u.to[0],u.to[1]+(1-k)*1.3,u.to[2]);m.rotation.set(0,u.ry+(1-k)*1.4,0);const s=mix(.2,1,k);m.scale.setScalar(s)}
   else{k=sm(.1+u.d+u.i*.003,.32+u.d+u.i*.003,p);const f=1-k,b=t*.35*u.w;
    m.position.set(mix(u.c[0]+sin(b)*.12,u.to[0],k),mix(u.c[1]+cos(b*1.2)*.14,u.to[1],k)+sin(k*PI)*.35,mix(u.c[2],u.to[2],k));m.rotation.set((u.q[0]+b*.25)*f,mix(u.q[1]+b*.2,u.ry,k),u.q[2]*f)}}
   g.rotation.y=mix(-.25,.22,p);const z=mix(1,1.22,sm(.5,.9,p));g.scale.setScalar(z);g.position.y=mix(0,.25,sm(.5,.9,p))}}};

/* טוסט: נקניקייה שמורכבת שכבה אחרי שכבה */
S.toast=()=>{const g=new T.Group(),q=new T.Group();g.add(q);floor(g,-1.75,.22);
 const crust=tex(512,256,(c,w,h)=>{const l=c.createLinearGradient(0,0,0,h);l.addColorStop(0,'#c67a2c');l.addColorStop(.5,'#dd9a45');l.addColorStop(1,'#c67a2c');c.fillStyle=l;c.fillRect(0,0,w,h);for(let i=0;i<900;i++){c.fillStyle=`rgba(${i%2?'110,55,10':'255,214,140'},${R()*.13})`;c.beginPath();c.ellipse(R()*w,R()*h,4+R()*16,2+R()*7,0,0,7);c.fill()}});
 const bm=phy('#fff',{map:crust,roughness:.42,clearcoat:.35,clearcoatRoughness:.45}),crumb=std('#f3cf8c',.95);
 function bun(up){const b=new T.Group(),L=2.05,rr=.86,sh=new T.CapsuleGeometry(rr,L*2-rr*.6,14,48,1);
  const p=sh.attributes.position;for(let i=0;i<p.count;i++){let x=p.getX(i),z=p.getZ(i),y=p.getY(i);p.setXYZ(i,y,max(0,x*(1+.05*cos(y*1.6)))*.86,z)}
  sh.computeVertexNormals();b.add(M(sh,bm));
  const s=new T.Shape(),l=L-rr*.3;s.absarc(l,0,rr*.985,-PI/2,PI/2);s.absarc(-l,0,rr*.985,PI/2,PI*1.5);
  const f=M(new T.ExtrudeGeometry(s,{depth:.07,bevelEnabled:true,bevelSize:.02,bevelThickness:.03,bevelSegments:3}),crumb,0,.03,0);f.rotation.x=PI/2;b.add(f);if(!up)b.rotation.x=PI;return b}
 const top=bun(1),bot=bun(0);
 const saus=M(new T.CapsuleGeometry(.41,3.95,16,40),phy('#a83320',{roughness:.28,clearcoat:.7,clearcoatRoughness:.25}));saus.rotation.z=PI/2;const sg=new T.Group();sg.add(saus);
 for(let i=-3;i<=3;i++){const c=M(new T.TorusGeometry(.405,.022,8,40,PI),std('#5b170d',.6),i*.55,0,0);c.rotation.set(0,PI/2-.35,0);sg.add(c)}
 class Sq extends T.Curve{constructor(a,f,ph){super();this.a=a;this.f=f;this.p=ph}getPoint(t,o=new T.Vector3()){const x=(t-.5)*3.9,z=sin(t*this.f+this.p)*this.a;return o.set(x,sqrt(max(0,.17-z*z))+.035,z)}}
 const must=M(new T.TubeGeometry(new Sq(.24,40,0),260,.075,12),phy('#F8C51C',{roughness:.22,clearcoat:.8}));
 const ket=M(new T.TubeGeometry(new Sq(.2,30,1.5),260,.06,12),phy('#D3231F',{roughness:.2,clearcoat:.9}));
 const lg=new T.PlaneGeometry(4.5,2.15,120,40),lp=lg.attributes.position;for(let i=0;i<lp.count;i++){const x=lp.getX(i),y=lp.getY(i),e=(abs(y)/1.07)**2.4;lp.setXYZ(i,x,e*(.13*sin(x*7+y)+.08*sin(x*13.3))+.02*sin(x*4),y*(1+.05*sin(x*5)))}lg.computeVertexNormals();
 const let_=M(lg,std('#79b43c',.55,0,{side:T.DoubleSide}));
 const pk=new T.Group();for(let i=0;i<7;i++){const s=i%2?1:-1,a=M(new T.CylinderGeometry(.29,.29,.075,32),phy('#7d9a2b',{roughness:.3,clearcoat:.5}),-1.65+i*.55,0,s*.38);a.add(M(new T.CylinderGeometry(.25,.25,.082,32),std('#a9bf45',.4)));a.rotation.set(.25*s,0,.1);pk.add(a)}
 // סדר מלמטה למעלה, גובה מפוזר, גובה מורכב
 const Ls=[[bot,-1.65,-.42],[let_,-1.0,-.36],[pk,-.42,-.25],[sg,.2,.06],[must,.95,.06],[ket,1.35,.075],[top,2.0,.3]];Ls.forEach(l=>q.add(l[0]));
 q.rotation.order='YXZ';
 return{g,cam:[0,2.3,8.6],fit:[5.5,5.7],up(p,t){Ls.forEach(([o,a,b],i)=>{const k=back(sm(.12+i*.045,.44+i*.045,p));o.position.y=mix(a+sin(t*.9+i)*.05,b,k);if(o!==bot)o.rotation.y=(1-k)*(i%2?.16:-.12)});
  q.rotation.y=mix(-.5,.5,sm(0,1,p))+sin(t*.3)*.04;q.rotation.z=mix(-.1,.06,p);q.position.y=mix(-.15,-.35,sm(.4,.7,p));q.scale.setScalar(mix(.92,1.1,sm(.5,.95,p)))}}};

/* שלום: מישראל ללוס אנג׳לס */
S.shalom=()=>{const g=new T.Group(),e=new T.Group();g.add(e);const r=2.05;
 e.add(M(new T.SphereGeometry(r*.985,64,48),phy('#0d2450',{roughness:.55,clearcoat:.4,emissive:'#071a3e'}),0,0,0,false));
 const bin=atob(LAND),pts=[];const v=(la,lo,k=r)=>{const f=la*PI/180,l=lo*PI/180;return new T.Vector3(cos(f)*sin(l)*k,sin(f)*k,cos(f)*cos(l)*k)};
 for(let i=0;i<N;i++)if(bin.charCodeAt(i>>3)&(1<<(i&7))){const y=1-2*(i+.5)/N;pts.push(v(Math.asin(y)*180/PI,(i*137.50776405)%360))}
 const im=new T.InstancedMesh(new T.CircleGeometry(.0235,8),new T.MeshBasicMaterial({color:'#8fd0ff'}),pts.length),o=new T.Object3D();pts.forEach((x,i)=>{o.position.copy(x);o.lookAt(x.clone().multiplyScalar(2));o.updateMatrix();im.setMatrixAt(i,o.matrix)});e.add(im);
 const halo=M(new T.SphereGeometry(r*1.16,48,32),new T.ShaderMaterial({transparent:true,depthWrite:false,side:T.BackSide,blending:T.AdditiveBlending,vertexShader:'varying vec3 n;varying vec3 w;void main(){n=normalize(normalMatrix*normal);vec4 q=modelViewMatrix*vec4(position,1.);w=normalize(q.xyz);gl_Position=projectionMatrix*q;}',fragmentShader:'varying vec3 n;varying vec3 w;void main(){float f=pow(clamp(dot(n,w),0.,1.),2.6);gl_FragColor=vec4(.16,.5,1.,f*1.5);}'}),0,0,0,false);g.add(halo);
 const A=v(31.9,34.8),B=v(34.05,-118.24),an=A.angleTo(B);
 class Arc extends T.Curve{getPoint(t,q=new T.Vector3()){const s=sin(an);return q.copy(A).multiplyScalar(sin((1-t)*an)/s).addScaledVector(B,sin(t*an)/s).multiplyScalar(1+.3*sin(t*PI))}}
 const arc=new Arc(),ag=new T.TubeGeometry(arc,200,.024,10),am=M(ag,new T.MeshBasicMaterial({color:'#fff'}),0,0,0,false);e.add(am);const cnt=ag.index.count;
 const dot=(p,c)=>{const d=new T.Group();d.add(M(new T.SphereGeometry(.062,20,16),new T.MeshBasicMaterial({color:c}),0,0,0,false));const ring=M(new T.RingGeometry(.1,.122,40),new T.MeshBasicMaterial({color:c,transparent:true,side:T.DoubleSide}),0,0,0,false);d.add(ring);d.position.copy(p);d.lookAt(p.clone().multiplyScalar(2));d.userData.r=ring;e.add(d);return d};
 const da=dot(A,'#fff'),db=dot(B,'#5CC3FF'),pl=M(new T.SphereGeometry(.07,20,16),new T.MeshBasicMaterial({color:'#5CC3FF'}),0,0,0,false);e.add(pl);
 // המגן מהלוגו
 const s=new T.Shape();s.moveTo(0,1.05);s.bezierCurveTo(.4,.85,.75,.8,1,.8);s.bezierCurveTo(1.05,-.1,.75,-.8,0,-1.2);s.bezierCurveTo(-.75,-.8,-1.05,-.1,-1,.8);s.bezierCurveTo(-.75,.8,-.4,.85,0,1.05);
 const ex=(sh,d,m,z)=>M(new T.ExtrudeGeometry(sh,{depth:d,bevelEnabled:true,bevelSize:.03,bevelThickness:.04,bevelSegments:5,curveSegments:40}),m,0,0,z);
 const sh=new T.Group();sh.add(ex(s,.16,phy('#fff',{roughness:.2,metalness:.1,clearcoat:1}),-.08));
 const mk=new T.TextureLoader().load(new URL('case-shalom/shield-mark.webp',import.meta.url).href,t=>{pl2.scale.x=t.image.width/t.image.height});mk.colorSpace=T.SRGBColorSpace;mk.anisotropy=8;const pl2=M(new T.PlaneGeometry(1.52,1.52),new T.MeshBasicMaterial({map:mk,transparent:true,toneMapped:false}),0,-.06,.135,false);sh.add(pl2);g.add(sh);
 const qa=new T.Quaternion(),qb=new T.Quaternion(),Z=new T.Vector3(0,0,1),up=(la,lo)=>new T.Quaternion().setFromEuler(new T.Euler(la*PI/180*.75,-lo*PI/180,0,'XYZ'));qa.copy(up(28,28));qb.copy(up(30,-108));
 const mid=up(48,-40);
 return{g,cam:[0,.2,8.4],fit:[5,5],up(p,t){const k=sm(.12,.62,p);e.quaternion.copy(k<.5?qa.clone().slerp(mid,sm(0,1,k*2)):mid.clone().slerp(qb,sm(0,1,k*2-1)));
   const n=Math.floor(cnt*k/60)*60;ag.setDrawRange(0,n);am.visible=n>0;pl.position.copy(arc.getPoint(k));pl.visible=k>.01&&k<.995;
   [da,db].forEach((d,i)=>{const z=(t*.6+i*.5)%1;d.userData.r.scale.setScalar(1+z*1.6);d.userData.r.material.opacity=1-z;d.visible=!i||k>.9});
   const h=back(sm(.68,.86,p));sh.visible=h>.01;sh.scale.setScalar(.01+h*1.12);sh.position.set(0,.05,mix(1.6,3,cl(h)));sh.rotation.y=(1-cl(h))*-3+sin(t*.7)*.22;sh.rotation.x=sin(t*.5)*.06;
   const q=sm(.68,.86,p);e.scale.setScalar(1-.1*q);halo.scale.setScalar(1-.1*q)}}};

/* עידן: משושה אחד שהופך לכוורת */
S.idan=()=>{const g=new T.Group();
 const hs=(r,c=0)=>{const s=c||new T.Shape();for(let i=0;i<6;i++){const a=PI/6+i*PI/3;s[i?'lineTo':'moveTo'](cos(a)*r,sin(a)*r)}s.closePath();return s};
 const ring=(o,i,d)=>{const s=hs(o);s.holes.push(hs(i,new T.Path()));return new T.ExtrudeGeometry(s,{depth:d,bevelEnabled:true,bevelSize:.025,bevelThickness:.03,bevelSegments:4})};
 const G1=ring(.88,.62,.34),G2=ring(.5,.33,.5),G3=new T.ExtrudeGeometry(hs(.2),{depth:.64,bevelEnabled:true,bevelSize:.025,bevelThickness:.03,bevelSegments:4});
 const Ms=[phy('#1f5bff',{metalness:.35,roughness:.22,clearcoat:1}),phy('#eef2fb',{metalness:.75,roughness:.2}),phy('#0b1024',{metalness:.4,roughness:.25,clearcoat:1})];
 const C=[[0,0]];for(let q=-2;q<=2;q++)for(let r=-2;r<=2;r++)if((q||r)&&abs(q+r)<=2)C.push([q,r]);
 const first=[[1,-1],[1,0]];C.sort((a,b)=>{const f=c=>c[0]===0&&c[1]===0?0:first.some(x=>x[0]===c[0]&&x[1]===c[1])?1:2+max(abs(c[0]),abs(c[1]),abs(c[0]+c[1]));return f(a)-f(b)});
 const H=C.map(([q,r],i)=>{const h=new T.Group(),v=i%3,a=[[1,2,0],[0,1,2],[2,0,1]][v];h.add(M(G1,Ms[a[1]]),M(G2,Ms[a[0]]),M(G3,Ms[a[2]]));h.children.forEach(m=>m.position.z=-.2);
  h.userData={x:(q+r/2)*1.64,y:-r*1.42,r:R()*6,d:max(abs(q),abs(r),abs(q+r))};g.add(h);return h});
 return{g,cam:[0,0,9.6],fit:[6.6,6.4],up(p,t){const one=1-sm(.2,.42,p),big=sm(.62,.9,p);
  H.forEach((h,i)=>{const u=h.userData;let k=i===0?1:i<3?back(sm(.2+i*.04,.4+i*.04,p)):back(sm(.6+u.d*.05+(i%6)*.012,.76+u.d*.05+(i%6)*.012,p));
   h.visible=k>.005;const s=max(.001,k);h.scale.setScalar(s*mix(1,1,1));const w=sin(t*.8+u.x+u.y)*.1;h.position.set(u.x*mix(1.5,1,cl(k)),u.y*mix(1.5,1,cl(k)),mix(-3,0,cl(k))+w*(1+big));h.children[1].position.z=-.2+.12*sin(t*.9+u.r);h.children[2].position.z=-.2+.18*sin(t*.9+u.r+1);h.rotation.z=(1-cl(k))*2;});
  const z=mix(mix(2.5,1.45,1-one),.8,big);g.scale.setScalar(z);const c=1-big;const off=(1-one)*c;g.position.set(-.82*z*off*1.0,-.0,0);
  g.rotation.set(mix(-.32,-.5,big)+sin(t*.4)*.05,mix(-.6,.45,p)+sin(t*.3)*.08,0)}}};

/* דקלה: דלת שנפתחת */
S.dikla=()=>{const g=new T.Group(),q=new T.Group();g.add(q);const fy=-2;
 const wall=std('#eef1e6',.95),wood=phy('#3f6b4a',{roughness:.5,clearcoat:.25}),dk=phy('#355c40',{roughness:.55}),brass=phy('#c9a35a',{metalness:1,roughness:.25});
 const W=5.4,Hh=4.7,dw=.92,dh=2.5;const s=new T.Shape();s.moveTo(-W/2,0);s.lineTo(W/2,0);s.lineTo(W/2,Hh-1);s.absarc(W/2-1,Hh-1,1,0,PI/2);s.lineTo(-W/2+1,Hh);s.absarc(-W/2+1,Hh-1,1,PI/2,PI);s.closePath();
 const arch=(c,w,h)=>{c.moveTo(-w,0);c.lineTo(-w,h);c.absarc(0,h,w,PI,0,true);c.lineTo(w,0);c.closePath();return c};
 s.holes.push(arch(new T.Path(),dw+.02,dh));const wm=M(new T.ExtrudeGeometry(s,{depth:.3,bevelEnabled:true,bevelSize:.03,bevelThickness:.03,curveSegments:40}),wall,0,fy,-.3);q.add(wm);
 const fr=arch(new T.Shape(),dw+.16,dh);fr.holes.push(arch(new T.Path(),dw,dh));q.add(M(new T.ExtrudeGeometry(fr,{depth:.12,bevelEnabled:true,bevelSize:.015,bevelThickness:.02,curveSegments:40}),std('#fdfcf7',.6),0,fy,0));
 const hinge=new T.Group();hinge.position.set(-dw+.01,fy,-.02);q.add(hinge);const door=new T.Group();door.position.x=dw-.01;hinge.add(door);
 door.add(M(new T.ExtrudeGeometry(arch(new T.Shape(),dw-.025,dh),{depth:.09,bevelEnabled:true,bevelSize:.01,bevelThickness:.012,curveSegments:40}),wood,0,.02,-.05));
 door.add(M(new T.ExtrudeGeometry(arch(new T.Shape(),dw-.24,.72),{depth:.03,bevelEnabled:true,bevelSize:.02,bevelThickness:.02,curveSegments:40}),dk,0,1.86,.055));
 door.add(box(1.36,1.25,.05,dk,0,.98,.07,.02));const kn=M(new T.SphereGeometry(.075,24,20),brass,.68,1.52,.15);door.add(kn);const kn2=kn.clone();kn2.position.z=-.13;door.add(kn2);door.add(M(new T.CylinderGeometry(.055,.055,.03,24).rotateX(PI/2),brass,.68,1.52,.07));
 // הפנים
 const inn=std('#fff1d6',.9,0,{emissive:'#ffcf87',emissiveIntensity:.55});q.add(box(3.6,3.9,.05,inn,0,fy+1.95,-2.5));q.add(box(3.6,.06,2.3,std('#c99a62',.6),0,fy-.02,-1.45));
 const bed=new T.Group();bed.position.set(.12,fy,-1.55);const lin=std('#fdfdf8',.9),gr=std('#a9bf94',.9);bed.add(box(1.5,.2,.75,lin,0,.86,0,.09),box(1.54,.08,.5,gr,-.1,.96,.02,.035),box(.36,.15,.5,lin,.52,1.02,0,.07));[[-.6,-.25],[.6,-.25],[-.6,.25],[.6,.25]].forEach(([x,z])=>bed.add(M(new T.CylinderGeometry(.03,.025,.78,12),std('#8b5f38',.6),x,.39,z)));q.add(bed);
 const lamp=new T.PointLight('#ffc477',0,9,1.6);lamp.position.set(0,fy+2.5,-1.1);q.add(lamp);
 // חוץ
 q.add(box(2.6,.14,1.35,std('#d8d6ca',.9),0,fy-.09,.75,.03));q.add(box(1.35,.045,.62,std('#b48a56',1),0,fy+.01,.78,.02));
 const pot=(x,z,k)=>{const o=new T.Group();o.add(M(new T.CylinderGeometry(.27,.2,.46,32),std('#c97e54',.85),0,.23,0));o.add(M(new T.CylinderGeometry(.24,.24,.02,32),std('#4a3424',1),0,.455,0));
  const lm=std('#4f8a55',.6,0,{side:T.DoubleSide}),lf=new T.SphereGeometry(.13,16,12);lf.scale(1,3.1,.12);lf.translate(0,.42,0);for(let i=0;i<15;i++){const l=M(lf,lm,0,.44,0);l.rotation.set(0,i*2.4,0);l.rotateX(.25+(i%5)*.19);l.scale.setScalar(.75+(i%4)*.14);o.add(l)}o.position.set(x,fy,z);o.scale.setScalar(k);q.add(o)};pot(1.75,.5,1.25);pot(-1.8,.42,.95);
 // תיק הטיפולים
 const bag=new T.Group();bag.add(box(.78,.5,.32,phy('#26402d',{roughness:.6}),0,.27,0,.09));const hd=M(new T.TorusGeometry(.2,.025,12,32,PI),brass,0,.51,0);bag.add(hd);const tw=M(new T.CylinderGeometry(.11,.11,.6,24),lin,0,.58,.0);tw.rotation.z=PI/2;bag.add(tw);bag.position.set(.42,fy-.02,1.25);bag.rotation.y=-.3;q.add(bag);
 floor(g,fy-.17,.18);
 return{g,cam:[1.1,.9,9.4],fit:[5.8,5.6],up(p,t){const k=sm(.16,.62,p);hinge.rotation.y=k*1.95+.03;lamp.intensity=k*34;inn.emissiveIntensity=.12+k*.55;const b=sm(.62,.9,p);bag.position.set(mix(.46,.2,b),fy+mix(0,.02,b)+sin(b*PI)*.35,mix(1.2,-.35,b));bag.rotation.y=mix(-.3,-.1,b);
  q.rotation.y=mix(-.42,.1,sm(0,.9,p))+sin(t*.35)*.015;const z=mix(1,1.18,sm(.55,1,p));q.scale.setScalar(z);q.position.y=mix(0,.45,sm(.55,1,p))}}};

/* משה נתן: ממעטפת למשרד גמור */
S.natan=()=>{const g=new T.Group(),q=new T.Group();g.add(q);q.position.y=-.9;
 const con=std('#a7abb0',.95),con2=std('#b9bdc1',.95),blk=std('#15181d',.45,.4),wd=tex(256,256,(c,w,h)=>{c.fillStyle='#b07a45';c.fillRect(0,0,w,h);for(let i=0;i<70;i++){c.strokeStyle=`rgba(80,45,15,${.05+R()*.14})`;c.lineWidth=1+R()*2;c.beginPath();const y=R()*h;c.moveTo(0,y);c.bezierCurveTo(w*.3,y+R()*8,w*.6,y-R()*8,w,y);c.stroke()}});
 const wood=std('#fff',.55,0,{map:wd}),wht=std('#f6f5f1',.8),nav=std('#0f2a5a',.7),org=phy('#E8752A',{roughness:.5}),gl=phy('#cfe6f5',{roughness:.04,transparent:true,opacity:.22,metalness:0,envMapIntensity:2}),leaf=std('#4c8a4f',.7);
 q.add(box(6,.24,4.4,con,0,-.12,0,.03));const plank=box(5.72,.04,4.12,wood,0,.02,0,.01);q.add(plank);
 const back_=box(6,2.3,.16,con2,0,1.15,-2.12),side=new T.Group();q.add(back_);
 // קיר צד עם חלונות
 [[-1.95,.3],[-.62,.22],[.72,.22],[2.05,.3]].forEach(([z,w])=>side.add(box(.16,2.3,w,con2,-2.92,1.15,z)));side.add(box(.16,.5,4.3,con2,-2.92,.25,0),box(.16,.3,4.3,con2,-2.92,2.15,0));q.add(side);
 const it=[];const add=(o,d,m='y',a=1.6)=>{o.traverse(x=>{});o.userData={d,m,a,y:o.position.y,x:o.position.x};q.add(o);it.push(o)};const gp=(x,y,z,...c)=>{const o=new T.Group();o.position.set(x,y,z);o.add(...c);return o};
 [-1.28,.05,1.38].forEach((z,i)=>add(gp(-2.92,1.25,z,box(.05,1.5,1.12,gl,0,0,0,.01),box(.1,.05,1.12,blk,0,.74,0,.01),box(.1,.05,1.12,blk,0,-.74,0,.01),box(.09,1.5,.04,blk,0,0,0,.01)),.0+i*.03,'s'));
 add(box(5.7,2.2,.03,wht,.06,1.16,-2.02,.01),.08,'s');
 // מחיצות זכוכית
 const pane=(w,h)=>{const o=new T.Group();o.add(box(w,h,.03,gl,0,h/2,0,.005),box(w,.05,.06,blk,0,h,0,.01),box(w,.05,.06,blk,0,.02,0,.01),box(w,.03,.05,blk,0,h*.68,0,.01));for(const x of[-w/2,w/2])o.add(box(.05,h+.04,.06,blk,x,h/2,0,.01));return o};
 for(let i=0;i<3;i++){const o=pane(.86,1.9);o.position.set(.62,.04,-1.56+i*.9);o.rotation.y=PI/2;add(o,.2+i*.05)}
 for(let i=0;i<2;i++){const o=pane(1.02,1.9);o.position.set(1.18+i*1.08,.04,.75);add(o,.34+i*.05)}
 // חדר ישיבות
 const ch=(x,z,r,m=nav)=>{const o=gp(x,.04,z,box(.36,.07,.36,m,0,.42,0,.03),box(.36,.42,.06,m,0,.66,-.17,.03),M(new T.CylinderGeometry(.025,.025,.38,10),blk,0,.2,0),M(new T.CylinderGeometry(.16,.17,.03,20),blk,0,.02,0));o.rotation.y=r;return o};
 add(gp(1.85,.04,-.55,box(1.5,.07,.78,wood,0,.72,0,.03),box(.08,.7,.5,blk,-.5,.35,0,.02),box(.08,.7,.5,blk,.5,.35,0,.02)),.42);
 [[1.4,-1.18,0],[2.25,-1.18,0],[1.4,.1,PI],[2.25,.1,PI]].forEach(([x,z,r],i)=>add(ch(x,z,r),.48+i*.03));
 add(box(1.3,.72,.05,blk,1.85,1.35,-1.97,.02),.5,'s');
 // מטבחון עץ
 add(gp(-1.0,.04,-1.72,box(2.1,.82,.55,wood,0,.41,0,.02),box(2.16,.05,.6,blk,0,.85,0,.01),box(2.1,.55,.34,wood,0,1.75,-.1,.02),box(2.1,.02,.02,std('#ffd9a0',.5,0,{emissive:'#ffb65a',emissiveIntensity:2}),0,1.46,.02,.005)),.3);
 // עמדות
 [[-1.6,.35],[-1.6,1.45]].forEach(([x,z],i)=>{add(gp(x,.04,z,box(1.3,.05,.62,wht,0,.7,0,.02),box(.05,.68,.56,org,-.6,.35,0,.01),box(.05,.68,.56,org,.6,.35,0,.01),box(.52,.32,.03,blk,0,.98,-.12,.01),box(.05,.14,.05,blk,0,.79,-.12,.01)),.55+i*.06);add(ch(x,z+.5,PI,org),.62+i*.06)});
 [-1.6,1.85].forEach((x,i)=>{const o=gp(x,2.0,i?-.55:.9,M(new T.CylinderGeometry(.008,.008,.7,6),blk,0,.35,0),M(new T.SphereGeometry(.2,24,12,0,PI*2,0,PI/2),org,0,-.05,0),M(new T.SphereGeometry(.08,16,12),std('#fff0cf',.5,0,{emissive:'#ffcf87',emissiveIntensity:2.5}),0,-.03,0));add(o,.72+i*.04,'d')});
 const pl=(x,z)=>{const o=gp(x,.04,z,M(new T.CylinderGeometry(.17,.13,.32,24),wht,0,.16,0));for(let i=0;i<9;i++){const g0=new T.SphereGeometry(.09,12,8);g0.scale(1,3.4,.18);g0.translate(0,.32,0);const l=M(g0,leaf,0,.3,0);l.rotation.y=i*2.4;l.rotateX(.2+(i%4)*.2);o.add(l)}return o};add(pl(.2,1.7),.76);add(pl(2.7,1.6),.8);
 floor(g,-1.16,.17,18);
 return{g,cam:[5.4,5.2,7.4],fit:[7.4,5.6],up(p,t){const f=sm(.1,.18,p);plank.scale.x=max(.001,sm(.12,.26,p));plank.position.x=-2.86+2.86*plank.scale.x;
  for(const o of it){const u=o.userData,a=.18+u.d*.72,k=back(cl((p-a)/.13));o.visible=k>.005;const s=max(.001,k);
   if(u.m==='y'){o.position.y=u.y+(1-k)*u.a;o.scale.setScalar(mix(.5,1,s))}else if(u.m==='s')o.scale.set(1,s,1);else{o.position.y=u.y+(1-k)*1.2;o.scale.setScalar(s)}}
  q.rotation.y=mix(-.3,.28,p)+sin(t*.25)*.03}}};

/* חלון שנפתח. משמש גם לסטודיו האינטראקטיבי */
function win(studio){const g=new T.Group(),q=new T.Group();g.add(q);const al=phy('#23262b',{metalness:.7,roughness:.35}),gl=phy('#d8ecf8',{roughness:.03,transparent:true,opacity:.16,envMapIntensity:2.2}),wal=std('#efe7dc',.95),fl=std('#c9a27a',.6);
 const sky=new T.ShaderMaterial({uniforms:{a:{value:new T.Color('#6fb4e8')},b:{value:new T.Color('#e8f3fb')}},vertexShader:'varying vec2 u;void main(){u=uv;gl_Position=projectionMatrix*modelViewMatrix*vec4(position,1.);}',fragmentShader:'varying vec2 u;uniform vec3 a;uniform vec3 b;void main(){gl_FragColor=vec4(mix(b,a,smoothstep(.25,.9,u.y)),1.);\n#include <colorspace_fragment>\n}'});
 const H=2.5;const wl=box(1,3.34,.3,wal,0,0,0,.02),wr=box(1,3.34,.3,wal,0,0,0,.02),wt=box(1,1,.3,wal,0,0,0,.02);q.add(wl,wr,wt);
 q.add(box(6.4,.12,3.4,fl,0,-1.71,1.5,.02));const out=box(6.4,.12,1.6,std('#d9d3c6',.9),0,-1.72,-.95,.02);q.add(out);
 const sk=M(new T.PlaneGeometry(5.9,3.1),sky,0,-.15,-1.75,false);q.add(sk);
 const hill=(y,c,a,o)=>{const s=new T.Shape();s.moveTo(-2.95,-1.7);for(let i=0;i<=40;i++){const x=-2.95+i*.1475;s.lineTo(x,y+sin(x*a+o)*.22+sin(x*a*2.3+o)*.08)}s.lineTo(2.95,-1.7);const m=std(c,1);q.add(M(new T.ShapeGeometry(s),m,0,0,-1.74+o*.012,false));return m};const h1=hill(-.35,'#7fa38f',1.1,1),h2=hill(-.8,'#54815f',1.5,3);
 const fr={t:box(1,.09,.2,al,0,0,0),b:box(1,.07,.2,al,0,0,0),l:box(.09,H,.2,al,0,0,0),r:box(.09,H,.2,al,0,0,0)};Object.values(fr).forEach(m=>q.add(m));
 const P=[0,1,2,3].map(i=>{const o=new T.Group(),e={g:box(1,H-.14,.02,gl,0,0,0,.004),t:box(1,.055,.05,al,0,H/2-.07,0),b:box(1,.055,.05,al,0,-H/2+.07,0),l:box(.055,H-.1,.05,al,0,0,0),r:box(.055,H-.1,.05,al,0,0,0)};e.g.castShadow=false;Object.values(e).forEach(m=>o.add(m));o.userData=e;q.add(o);return o});
 const so=std('#f4f0e8',.95),cu=std('#B3246C',.9);const sofa=new T.Group();sofa.add(box(.95,.3,1.7,so,0,.25,0,.1),box(.28,.62,1.7,so,.42,.45,0,.1),box(.95,.42,.25,so,0,.35,-.82,.09),box(.95,.42,.25,so,0,.35,.82,.09),box(.16,.4,.42,cu,.2,.58,-.4,.07));sofa.position.set(2.35,-1.65,1.5);q.add(sofa);
 const rug=M(new T.CylinderGeometry(.95,.95,.02,48),std('#a94a78',1),0,-1.64,1.65);q.add(rug);const tb=new T.Group();tb.add(M(new T.CylinderGeometry(.42,.42,.05,40),std('#8a5a34',.5),0,.42,0),M(new T.CylinderGeometry(.03,.03,.4,12),al,0,.2,0),M(new T.CylinderGeometry(.22,.22,.02,24),al,0,.01,0));tb.position.set(0,-1.63,1.65);q.add(tb);
 const st={open:0,w:4.2,h:.35,col:null};const c1=new T.Color(),D=[['#f6a86a','#ffe3bd','#ffb070'],['#5fb0ea','#e9f5fc','#fff4e2'],['#5b4a8c','#ff9e6b','#ff8a4d']];
 function lay(){const w=st.w,y=-1.65+H/2;[[fr.t,0,1],[fr.b,0,-1]].forEach(([m,_,s])=>{m.scale.x=w;m.position.set(0,y+s*(H/2),0)});fr.l.position.set(-w/2,y,0);fr.r.position.set(w/2,y,0);const sw=(6.4-w)/2;wl.scale.x=wr.scale.x=max(.01,sw);wl.position.set(-w/2-sw/2,.02,0);wr.position.set(w/2+sw/2,.02,0);wt.scale.x=w;wt.position.set(0,-1.65+H+.05+.45,0);wt.scale.y=.8+0;wt.position.y=-1.65+H+.04+.4;
  wl.scale.y=wr.scale.y=1;const pw=w/4;P.forEach((o,i)=>{const e=o.userData;[e.g,e.t,e.b].forEach(m=>m.scale.x=pw);e.l.position.x=-pw/2+.03;e.r.position.x=pw/2-.03;let x=(i-1.5)*pw;if(i===1)x-=st.open*pw*.92;if(i===2)x+=st.open*pw*.92;o.position.set(x,y,(i===1||i===2)?.05:-.03)})}
 return{g,st,cam:studio?[1.2,.7,8.2]:[2.2,.9,8.2],fit:studio?[6.9,4.6]:[6.8,4.8],sun:[-2,4,-5],up(p,t,L){if(!studio){st.open=sm(.12,.5,p);st.h=mix(.12,.98,sm(.45,1,p));st.w=4.2}
  lay();const h=st.h*2,i=h<1?0:1,k=h-i,j=i+1;const cc=(n,o)=>o.set(D[i][n]).lerp(c1.set(D[j][n]),k);cc(0,sky.uniforms.a.value);cc(1,sky.uniforms.b.value);if(L){cc(2,L.color);const a=mix(-1,1,st.h);L.position.set(a*4.5,2.4+2.6*(1-a*a),-5);L.intensity=3.4+1.2*(1-a*a)}
  const dim=mix(1,.62,sm(.7,1,st.h));h1.color.set('#7fa38f').multiplyScalar(dim);h2.color.set('#54815f').multiplyScalar(dim);if(st.col)al.color.set(st.col);
  q.rotation.y=(studio?-.12:mix(-.34,.18,p))+sin(t*.3)*.015}}}
S.tools=()=>win(0);S.studio=()=>win(1);

export function mount(el,o){
 const cv=document.createElement('canvas');cv.setAttribute('aria-hidden','true');
 const r=new T.WebGLRenderer({canvas:cv,antialias:true,alpha:true,powerPreference:'high-performance'});
 const mob=()=>innerWidth<=900;r.setPixelRatio(min(devicePixelRatio||1,mob()?2:1.75));r.toneMapping=T.NeutralToneMapping;r.toneMappingExposure=1;r.shadowMap.enabled=true;r.shadowMap.type=T.PCFSoftShadowMap;
 const sc=new T.Scene(),pm=new T.PMREMGenerator(r);sc.environment=pm.fromScene(new RoomEnvironment(),.04).texture;sc.environmentIntensity=.62;
 const s=S[o.scene]();sc.add(s.g);const L=new T.DirectionalLight('#fff',2.6);L.position.set(...(s.sun||[-3.5,6,5]));L.castShadow=true;L.shadow.mapSize.set(1024,1024);Object.assign(L.shadow.camera,{left:-6,right:6,top:6,bottom:-6,near:.5,far:20});L.shadow.bias=-.0004;L.shadow.normalBias=.03;L.shadow.radius=6;sc.add(L);
 const cam=new T.PerspectiveCamera(30,1,.1,60),dir=new T.Vector3(...s.cam).normalize();el.appendChild(cv);
 let w=0,h=0,drag=0,vel=0,down=null;
 function size(){w=el.clientWidth;h=el.clientHeight;if(!w||!h)return;r.setSize(w,h,false);const m=mob()||o.plain===2;let fw=o.plain?.96:m?.94:.49,fh=o.plain?.94:m?(o.fh||.47):.8;const tn=Math.tan(15*PI/180),asp=w/h;const d=max(s.fit[1]/(2*tn*fh),s.fit[0]/(2*tn*asp*fw));cam.position.copy(dir).multiplyScalar(d);cam.lookAt(0,0,0);cam.aspect=asp;
  if(!o.plain)cam.setViewOffset(w,h,m?0:w*.235,m?-h*(o.dy||.185):-h*.03,w,h);cam.updateProjectionMatrix()}
 function draw(p,t){if(!w)size();if(!down){vel*=.93;drag+=vel;drag*=.97}s.up(p,t,s.sun?L:0);s.g.rotation.y=(s.g.rotation.y||0);sc.rotation.y=0;const y=s.g.rotation.y;s.g.rotation.y=y+drag;r.render(sc,cam);s.g.rotation.y=y}
 cv.addEventListener('pointerdown',e=>{down=e.clientX;cv.setPointerCapture(e.pointerId)});cv.addEventListener('pointermove',e=>{if(down===null)return;vel=(e.clientX-down)*.006;drag=cl(drag+vel,-1.2,1.2);down=e.clientX});['pointerup','pointercancel'].forEach(n=>cv.addEventListener(n,()=>down=null));
 new ResizeObserver(size).observe(el);size();return{draw,size,st:s.st,canvas:cv}}
