import { editions } from '../editions';
import { releaseSources, sourceOptions } from './sources';

export default defineAppConfig({
  duxt: {
    sources: releaseSources,
    editions,
    sourceOptions
  }
});
