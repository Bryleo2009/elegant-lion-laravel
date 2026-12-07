import test from 'node:test'
import assert from 'node:assert/strict'
import {fitDimensions, formatPhotoBytes, validatePhotoSource, MAX_SOURCE_BYTES} from '../../resources/js/barber-photo.js'

test('resize retains aspect ratio without upscaling', () => {
  assert.deepEqual(fitDimensions(4000,3000,1024), {width:1024,height:768})
  assert.deepEqual(fitDimensions(3000,4000,1024), {width:768,height:1024})
  assert.deepEqual(fitDimensions(320,200,1024), {width:320,height:200})
})
test('size label never rounds the server limit upward', () => {
  assert.equal(formatPhotoBytes(2*1024*1024), '2 MB')
  assert.equal(formatPhotoBytes(512*1024), '512 KB')
})
test('accept source larger than PHP limit for browser compression', () => {
  const limits={enabled:true,max_bytes:2*1024*1024}
  assert.doesNotThrow(()=>validatePhotoSource({type:'image/png',size:10*1024*1024},limits))
  assert.throws(()=>validatePhotoSource({type:'image/png',size:MAX_SOURCE_BYTES+1},limits),/25 MB/)
  assert.throws(()=>validatePhotoSource({type:'image/svg+xml',size:2000},limits),/JPG/)
  assert.throws(()=>validatePhotoSource({type:'image/jpeg',size:0},limits),/vacío/)
  assert.throws(()=>validatePhotoSource({type:'image/jpeg',size:2000},{enabled:false,max_bytes:0}),/no está disponible/)
})
