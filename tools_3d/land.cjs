const t=require('topojson-client'),w=require('world-atlas/land-110m.json');const g=t.feature(w,w.objects.land);
const P=[];g.features.forEach(f=>f.geometry.coordinates.forEach(p=>P.push(f.geometry.type==='Polygon'?[p]:p)));
const N=11000,b=Buffer.alloc(Math.ceil(N/8));let c=0;
const inr=(r,x,y)=>{let i=false;for(let a=0,j=r.length-1;a<r.length;j=a++){const[xa,ya]=r[a],[xj,yj]=r[j];if((ya>y)!==(yj>y)&&x<(xj-xa)*(y-ya)/(yj-ya)+xa)i=!i}return i};
for(let i=0;i<N;i++){const y=1-2*(i+.5)/N,la=Math.asin(y)*180/Math.PI;let lo=(i*137.50776405)%360;if(lo>180)lo-=360;
 if(la>-60&&P.some(p=>inr(p[0],lo,la)&&!p.slice(1).some(h=>inr(h,lo,la)))){b[i>>3]|=1<<(i&7);c++}}
require('fs').writeFileSync('land.js',`export const N=${N};export const LAND="${b.toString('base64')}";`);console.log(c)
