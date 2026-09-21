import { useEffect, useRef } from 'react';
import * as THREE from 'three';

type NodeData = {
  mesh: THREE.Mesh;
  base: THREE.Vector3;
  phase: number;
  speed: number;
  radius: number;
};

/**
 * Full-bleed auth backdrop: smooth CRM relationship network (contacts ↔ deals).
 * No wireframes / flat shading. Respects prefers-reduced-motion.
 */
export function AuthHeroScene() {
  const mountRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const mount = mountRef.current;
    if (!mount) return;

    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const scene = new THREE.Scene();
    scene.fog = new THREE.FogExp2(0x0b1220, 0.028);

    const camera = new THREE.PerspectiveCamera(38, 1, 0.1, 80);
    camera.position.set(0.2, 0.35, 9.5);

    const renderer = new THREE.WebGLRenderer({
      antialias: true,
      alpha: true,
      powerPreference: 'high-performance',
    });
    renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
    renderer.setClearColor(0x000000, 0);
    renderer.outputColorSpace = THREE.SRGBColorSpace;
    mount.appendChild(renderer.domElement);

    scene.add(new THREE.AmbientLight(0xe2e8f0, 0.45));
    const key = new THREE.PointLight(0xea580c, 2.1, 28, 2);
    key.position.set(-4, 3.5, 5);
    scene.add(key);
    const fill = new THREE.PointLight(0x64748b, 1.1, 30, 2);
    fill.position.set(5, -2, 4);
    scene.add(fill);
    const rim = new THREE.DirectionalLight(0xfdba74, 0.55);
    rim.position.set(-2, 4, -3);
    scene.add(rim);

    const root = new THREE.Group();
    // Bias network toward left so the login card on the right stays readable
    root.position.set(-1.35, 0.1, 0);
    scene.add(root);

    // Soft atmospheric glow orb (smooth, high segments)
    const glowGeo = new THREE.SphereGeometry(3.4, 64, 64);
    const glowMat = new THREE.MeshBasicMaterial({
      color: 0xc2410c,
      transparent: true,
      opacity: 0.07,
      depthWrite: false,
    });
    const glow = new THREE.Mesh(glowGeo, glowMat);
    glow.position.set(-0.4, 0.2, -1.5);
    root.add(glow);

    const NODE_COUNT = 34;
    const nodes: NodeData[] = [];
    const nodeMatContact = new THREE.MeshStandardMaterial({
      color: 0xf8fafc,
      emissive: 0xea580c,
      emissiveIntensity: 0.18,
      metalness: 0.15,
      roughness: 0.35,
    });
    const nodeMatDeal = new THREE.MeshStandardMaterial({
      color: 0xfdba74,
      emissive: 0xc2410c,
      emissiveIntensity: 0.32,
      metalness: 0.25,
      roughness: 0.28,
    });

    for (let i = 0; i < NODE_COUNT; i++) {
      const isDeal = i % 4 === 0;
      const radius = isDeal ? 0.11 + Math.random() * 0.07 : 0.055 + Math.random() * 0.05;
      const geo = new THREE.SphereGeometry(radius, 32, 32);
      const mesh = new THREE.Mesh(geo, isDeal ? nodeMatDeal : nodeMatContact);
      const base = new THREE.Vector3(
        (Math.random() - 0.42) * 7.5,
        (Math.random() - 0.5) * 4.6,
        (Math.random() - 0.5) * 3.8
      );
      mesh.position.copy(base);
      root.add(mesh);
      nodes.push({
        mesh,
        base: base.clone(),
        phase: Math.random() * Math.PI * 2,
        speed: 0.35 + Math.random() * 0.55,
        radius,
      });
    }

    // Connection lines between nearby nodes (CRM graph)
    const maxDist = 2.35;
    const linePositions: number[] = [];
    const links: { a: number; b: number }[] = [];
    for (let i = 0; i < NODE_COUNT; i++) {
      for (let j = i + 1; j < NODE_COUNT; j++) {
        const d = nodes[i]!.base.distanceTo(nodes[j]!.base);
        if (d < maxDist && Math.random() > 0.35) {
          links.push({ a: i, b: j });
          const a = nodes[i]!.base;
          const b = nodes[j]!.base;
          linePositions.push(a.x, a.y, a.z, b.x, b.y, b.z);
        }
      }
    }
    const lineGeo = new THREE.BufferGeometry();
    const linePosAttr = new THREE.Float32BufferAttribute(new Float32Array(linePositions), 3);
    lineGeo.setAttribute('position', linePosAttr);
    const lineMat = new THREE.LineBasicMaterial({
      color: 0xfb923c,
      transparent: true,
      opacity: 0.22,
      depthWrite: false,
    });
    const lines = new THREE.LineSegments(lineGeo, lineMat);
    root.add(lines);

    // Soft drifting dust (leads in motion)
    const dustCount = 180;
    const dustPos = new Float32Array(dustCount * 3);
    for (let i = 0; i < dustCount; i++) {
      dustPos[i * 3] = (Math.random() - 0.45) * 10;
      dustPos[i * 3 + 1] = (Math.random() - 0.5) * 6;
      dustPos[i * 3 + 2] = (Math.random() - 0.5) * 5;
    }
    const dustGeo = new THREE.BufferGeometry();
    dustGeo.setAttribute('position', new THREE.BufferAttribute(dustPos, 3));
    const dustMat = new THREE.PointsMaterial({
      color: 0xfed7aa,
      size: 0.035,
      transparent: true,
      opacity: 0.55,
      depthWrite: false,
      sizeAttenuation: true,
    });
    const dust = new THREE.Points(dustGeo, dustMat);
    root.add(dust);

    // Flowing "pipeline" ribbon — smooth tube along a curve
    const curve = new THREE.CatmullRomCurve3([
      new THREE.Vector3(-3.8, -1.4, 0.6),
      new THREE.Vector3(-1.8, 0.6, -0.4),
      new THREE.Vector3(0.2, -0.3, 0.8),
      new THREE.Vector3(1.6, 1.1, -0.2),
      new THREE.Vector3(3.2, 0.2, 0.5),
    ]);
    const tubeGeo = new THREE.TubeGeometry(curve, 120, 0.035, 12, false);
    const tubeMat = new THREE.MeshStandardMaterial({
      color: 0xea580c,
      emissive: 0x9a3412,
      emissiveIntensity: 0.4,
      metalness: 0.4,
      roughness: 0.25,
      transparent: true,
      opacity: 0.55,
    });
    const tube = new THREE.Mesh(tubeGeo, tubeMat);
    root.add(tube);

    // Pulse markers traveling along the pipeline curve
    const pulseMat = new THREE.MeshStandardMaterial({
      color: 0xfff7ed,
      emissive: 0xfb923c,
      emissiveIntensity: 0.9,
      metalness: 0.2,
      roughness: 0.2,
    });
    const pulses = [0, 0.33, 0.66].map((offset) => {
      const m = new THREE.Mesh(new THREE.SphereGeometry(0.09, 24, 24), pulseMat);
      m.userData.offset = offset;
      root.add(m);
      return m;
    });

    let frame = 0;
    const clock = new THREE.Clock();
    const tmp = new THREE.Vector3();

    const resize = () => {
      const w = mount.clientWidth || 1;
      const h = mount.clientHeight || 1;
      camera.aspect = w / h;
      camera.updateProjectionMatrix();
      renderer.setSize(w, h, false);
    };
    resize();
    const ro = new ResizeObserver(resize);
    ro.observe(mount);

    const updateLines = () => {
      const arr = linePosAttr.array as Float32Array;
      let k = 0;
      for (const link of links) {
        const A = nodes[link.a]!.mesh.position;
        const B = nodes[link.b]!.mesh.position;
        arr[k++] = A.x;
        arr[k++] = A.y;
        arr[k++] = A.z;
        arr[k++] = B.x;
        arr[k++] = B.y;
        arr[k++] = B.z;
      }
      linePosAttr.needsUpdate = true;
    };

    const renderOnce = (t: number) => {
      for (const n of nodes) {
        n.mesh.position.x = n.base.x + Math.sin(t * n.speed + n.phase) * 0.18;
        n.mesh.position.y = n.base.y + Math.cos(t * n.speed * 0.85 + n.phase) * 0.16;
        n.mesh.position.z = n.base.z + Math.sin(t * n.speed * 0.6 + n.phase * 1.3) * 0.12;
      }
      updateLines();

      for (const p of pulses) {
        const u = (t * 0.08 + Number(p.userData.offset || 0)) % 1;
        curve.getPointAt(u, tmp);
        p.position.copy(tmp);
        const s = 0.85 + Math.sin(t * 3 + Number(p.userData.offset || 0) * 10) * 0.2;
        p.scale.setScalar(s);
      }

      glow.scale.setScalar(1 + Math.sin(t * 0.4) * 0.04);
      dust.rotation.y = t * 0.04;
      root.rotation.y = Math.sin(t * 0.12) * 0.08;
      root.rotation.x = Math.sin(t * 0.09) * 0.04;

      camera.position.x = 0.2 + Math.sin(t * 0.15) * 0.25;
      camera.position.y = 0.35 + Math.cos(t * 0.12) * 0.12;
      camera.lookAt(-0.8, 0.05, 0);
      renderer.render(scene, camera);
    };

    if (reduceMotion) {
      renderOnce(1.2);
    } else {
      const tick = () => {
        frame = requestAnimationFrame(tick);
        renderOnce(clock.getElapsedTime());
      };
      frame = requestAnimationFrame(tick);
    }

    return () => {
      cancelAnimationFrame(frame);
      ro.disconnect();
      glowGeo.dispose();
      glowMat.dispose();
      nodeMatContact.dispose();
      nodeMatDeal.dispose();
      for (const n of nodes) {
        (n.mesh.geometry as THREE.BufferGeometry).dispose();
      }
      lineGeo.dispose();
      lineMat.dispose();
      dustGeo.dispose();
      dustMat.dispose();
      tubeGeo.dispose();
      tubeMat.dispose();
      pulseMat.dispose();
      for (const p of pulses) {
        (p.geometry as THREE.BufferGeometry).dispose();
      }
      renderer.dispose();
      if (renderer.domElement.parentNode === mount) {
        mount.removeChild(renderer.domElement);
      }
    };
  }, []);

  return <div ref={mountRef} className="auth-hero-scene" aria-hidden="true" />;
}
